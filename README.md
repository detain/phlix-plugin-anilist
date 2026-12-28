# phlix-plugin-anilist

[![tests](https://github.com/detain/phlix-plugin-anilist/actions/workflows/test.yml/badge.svg)][tests-ci]

[tests-ci]: https://github.com/detain/phlix-plugin-anilist/actions/workflows/test.yml

> AniList metadata provider for [Phlix](https://github.com/detain/phlix-server) —
> anime metadata and watchlist sync, over the AniList GraphQL API.

## Overview

Connects a Phlix server to [AniList](https://anilist.co) to enrich your media
library with anime metadata:

- **Metadata enrichment** — fetches titles, descriptions, genres, average scores,
  and cover images via the AniList GraphQL API.
- **Watchlist sync** — synchronizes your AniList status lists
  (CURRENT/COMPLETED/PLANNING/PAUSED/DROPPED; the rarely-used REPEATING status
  is deliberately not synced) back to Phlix: entries are mapped to local items
  through the host repository's metadata lookup (`mal_id`), and the synced
  AniList fields are written authoritatively for their own namespace. Host
  requirement (this leg only): the lookup ships in `phlix-server` commit
  `bfd4af98`, and no server release tag through v1.2.3 carries it — so the
  manifest floor (`phlix_min_server_version`) is **1.2.4**, the first server
  release that can carry the hook, and the host refuses installs below it
  (see **Requirements** below). If the hook is nonetheless absent at runtime
  — a build whose self-reported version outruns its code — the write-back is
  skipped entirely: the plugin logs a single warning per worker per enable
  cycle when the skip first fires (not once per entry; a disable+enable
  reports afresh) and stays in that mode until the hook answers.
  Enrichment and progress sync are unaffected.
- **Episode progress** — tracks which episodes you've completed for each series.
  A progress write fires on a stop event only when every link in the chain holds:
  playback reached the end, the item is episode-typed with an integer
  `episode_number`, and its AniList media id is resolvable locally — either the
  item's own `anilist_id` metadata (stamped by enrichment) or, for items not yet
  enriched, a `mal_id` already resolved in the current drain cycle's lookup memo
  (the stop path never dials AniList itself). A stop that cannot be mapped is
  skipped and logged at warning level, so lost progress is visible rather than
  silent.
- **Average score & favourites** — surfaces AniList average scores and the
  community favourites count (how many AniList users favourited a title).

It subscribes to `phlix.library.item.added` (throttled background enrichment)
and `phlix.playback.stopped` (episode progress sync). The gating rules are worth
knowing up front:

- **Every AniList feature needs both the access token and the AniList username**
  — the metadata lookups included. With either one missing, nothing runs (see
  **Settings** below).
- **The master toggle gates every AniList path on top of that.** With it off, no
  periodic sync timer is even armed, and ticks already in flight refuse to run.
- **The refusal is per-checkpoint, not instantaneous.** The gate is re-read at
  every sync tick, at every enrichment drain tick, and at every page boundary of
  an in-flight watchlist walk — a disable or reconfigure that lands mid-walk
  stops the walk before its next page fetch and logs the partial abort, and the
  entries the walk already wrote stay written. The event-driven paths
  (added-item enrichment and stopped-playback write-back) consult the master
  gate at their own entry and drain boundaries, and refuse in flight the same
  way.
- **The periodic sync answers to the two-term `syncGateOpen()` gate:** the full
  master gate — `enabled` on with `access_token` and `username` both set
  (`isConfigured()`) — AND the `sync_enabled` sub-toggle; see **States** below.

## Provider identity

The manifest declares `type: metadata-provider`, and the entry class backs
that declaration: `AniListPlugin` implements the shared
`Phlix\Shared\Metadata\MetadataSourceInterface` alongside the
lifecycle/configurable pair — the same first-class pattern the anidb and
myanimelist siblings ship (owner ruling `go`, S-anilist-023). The host
`PluginLoader` registers any entry instance that implements the interface into
its metadata `SourceRegistry` on enable and deregisters it on disable, so
`anilist` is a first-class member of the metadata pipeline instead of only a
library of event hooks.

- **Source name:** `anilist` (the constant `AniListPlugin::SOURCE_NAME`; a
  persisted ordering key, so it never changes).
- **Media types answered for:** `series` and `movie`. Anime is not its own
  item type in the host schema — `anime` is only a scanner/library label — so
  a source indexed under it would never be consulted; AniList titles live in
  libraries as ordinary `series`/`movie` items.

**What registration buys.** The host's background plugin enricher
(`phlix-server` `PluginMetadataEnricher`, eligible types `movie`/`series`)
consults every source *registered* for an item's type — registration, not the
priority list, is the gate. The consult drives the read-only triad
(`search()` → `getDetails()` / `getImages()`) and its records merge **under**
whatever the item already holds: a plugin value lands only where the field is
empty (gap-fill), so TMDB/IMDb data from the scan always wins a shared field.
The `metadata.provider_priority` admin lists sequence `anilist` against the
*other plugin* sources only; the shipped `movie`/`series` defaults do not name
`anilist`, and no position in those lists outranks a built-in.

**What it does not change.** The plugin's own event-driven chains are
unaffected and stay the primary enrichment route: `phlix.library.item.added`
still feeds the throttled drain queue (which keys its lookups on the item's
`mal_id` and writes the rich `anilist_*` projection through the host
repository), and `phlix.playback.stopped` still feeds the progress ladder.
The triad is a separate, read-only surface: it never persists, and it answers
the host's canonical merge vocabulary only (`title`, `overview`, `poster_url`,
`backdrop_url`, `genres`, `year`, `runtime`, `external_ids`) — the rich
`anilist_*` namespace is written solely by the drain.

**Declines without dialing.** Every triad leg checks the same two refusals the
drain makes before it spends a request: the full `isConfigured()` master gate
and the latched auth circuit (see **States**). An unconfigured or
circuit-open plugin answers `[]` from `search()`, `getDetails()` and
`getImages()` with zero HTTP. A genuine dial failure also degrades to the
contract's empty shape with one warning line rather than throwing into the
host's resolution path, and every dial the triad does make rides the same
`HttpClient` as the drain's, so it claims a slot from the shared per-account
request-budget ledger first (see **Election lock**).

**The AniList score is deliberately not offered as a host rating.** The
canonical rating slot a consulted source can fill is `imdb_rating` (the 0–10
headline scale), and the host's `metadata_ratings.source` column is a closed
ENUM (`imdb`, `tmdb`, `rt`, `aggregate`) with no `anilist` member — a
surfaced `ratings` row would be dropped by the matcher's non-ENUM guard, never
stored. AniList's `averageScore` therefore ships only through the plugin's own
projection (`anilist` namespace, `average_score`), as before.

## Requirements

- **Phlix server 1.2.4 or newer** — the machine-readable floor in `plugin.json`
  (`phlix_min_server_version`). The newest host capability a leg of this plugin
  depends on is the metadata reverse-lookup hook `ItemRepository::findByMetadataField`
  (phlix-server commit `bfd4af98`, the watchlist write-back's item mapping): no
  server release tag through v1.2.3 carries it, and it is an ancestor of current
  server master, so the first release that can carry it is the next tag — 1.2.4,
  the same floor the sibling trakt/lastfm/opensubtitles manifests ride. The host
  enforces the floor at install time (`PluginLoader::satisfiesServerVersion()`
  against `Phlix\Common\Version::STRING`; released servers report `1.2.3`), so
  installs of this manifest are refused on every tagged host until a >= 1.2.4
  server ships — the honest state of the dependency, not a bug in the version
  check. The runtime skip described in **Overview** stays as belt-and-braces for
  a build whose self-reported version outruns its code.
- **PHP 8.3+** with **ext-curl** and **ext-mbstring** — required. The default
  HTTP transport is blocking cURL, which needs ext-curl, and ext-mbstring
  backs the multibyte-safe scrubbing and truncation of stored text; both are
  declared in `composer.json`.
- **ext-sodium** — optional, declared in `composer.json` under `suggest`. It is
  what at-rest token encryption is built on: the shared
  `Phlix\Shared\Security\SodiumTokenCipher` probes for it once per use and
  degrades to "no cipher" (plaintext at rest, warned once per worker) when it
  is absent, so a sodium-less host runs this plugin exactly as it did before
  encryption existed. The server runtime ships it.
- **Optional async transport:** the cooperative
  [`Workerman\Http\Client`](https://github.com/workerman-php/http-client)
  (host-provided by the phlix server runtime) plus **ext-swoole** enables the
  non-blocking path, but only when it is actually safe: the client takes it
  only inside a live Swoole coroutine whose runtime hooks make the 1 ms tick
  yield, and never for `https` requests under Workerman's Swoole event loop —
  that regime is the host contract `phlix-server/src/Common/Http/EventLoopTls.php`
  registers as the blocking-cURL exception (`requiresBlockingCurl`), because
  there async TLS reads never see bytes and every request would false-timeout.
  The same branch law is mirrored in
  [`src/HttpClient.php`](src/HttpClient.php) (`coroutineRuntimeAvailable()`,
  `requiresBlockingCurl()`, `sleepHookUsable()` — see their docblocks).
- TLS verification is strict on **both** transports (peer verify, hostname
  check, no self-signed acceptance, HTTPS-only protocols, no redirects) and
  cannot be turned off — the bearer token in the `Authorization` header makes
  an unverified channel a token-theft vector.
- Both transports dial **direct**: the cURL path sets `CURLOPT_PROXY` to the
  empty string explicitly, so `http_proxy`/`ALL_PROXY` in the host environment
  cannot silently route AniList traffic (and its bearer token) through a MITM
  proxy, and the async path never reads those variables either.

## Install

From the Phlix admin **Plugins** section, paste this repo's URL:

```
https://github.com/detain/phlix-plugin-anilist
```

…or from the CLI:

```bash
php bin/phlix plugin:install https://github.com/detain/phlix-plugin-anilist
```

## Settings

Configure these in the Phlix admin **Plugins → Configure** dialog.

### When changes take effect

The plugin sees its settings only when the host hands them to it — at
wire/enable time, or through a live reconfigure on hosts that hot-apply
saves.

- **After changing ANY of these settings, disable + re-enable the plugin (or
  restart the server) for the change to land.** The current host persists an
  admin-UI save to the database without rewiring the running process.
- **This ordering matters most on first setup:** installing, toggling
  `enabled` on, and only then pasting the token leaves the plugin reporting
  enabled with `has_token` set while nothing syncs — enable wired it with
  empty settings, and nothing rewires until a disable+enable or restart.

When a configure() does run, the plugin reconciles its live state with it:

- The periodic sync timer is **armed when the sync gate opens** (token,
  username, master, and sub-toggle all on) and **disarmed when the gate
  closes**.
- It is **re-armed at the new cadence** when `sync_interval_minutes` changed —
  the old timer is taken down first, and only after the disarm is confirmed; a
  disarm that fails keeps the old timer on its old cadence with a loud warning
  rather than stacking a twin.
- **Token rotation lands on that configure() too:** the cached API client is
  dropped and rebuilt on the new bearer token (the `Authorization: Bearer …`
  credential AniList checks on every call) at the next call.

| Setting | Type | Required | Secret | Tier | Default |
|---|---|---|---|---|---|
| `enabled` | boolean | No | No | `standard` | `false` |
| `access_token` | string | No | Yes | `standard` | `null` |
| `token_encryption_key` | string | No | Yes | `advanced` | `null` |
| `username` | string | No | No | `standard` | `""` |
| `sync_enabled` | boolean | No | No | `advanced` | `true` |
| `sync_interval_minutes` | integer | No | No | `advanced` | `60` |
| `auto_match` | boolean | No | No | `advanced` | `true` |

**Required** and **Tier** describe the admin dialog, not the runtime:

- *Required* marks a field the host treats as mandatory (the dialog stars it
  and never hides it; every setting here is `No`, so each is labeled
  optional).
- *Tier* is the host's disclosure vocabulary (`standard` / `advanced`): the
  plugin configure form currently shows every declared setting — no advanced
  disclosure is implemented there yet — while the server never projects a
  required field as `advanced` (its settings masker enforces
  required→standard).
- **`access_token` and `username` are still hard runtime prerequisites even
  though the dialog marks them optional:** with either one missing, no AniList
  feature runs at all (see Overview).

What each setting does — the admin dialog renders only the one-line purpose
sentences from `plugin.json`; the full operator lore lives here:

- **`enabled`** — master switch for every AniList feature: watchlist sync,
  the plugin's own metadata enrichment, and the host metadata-provider
  pipeline this plugin registers into as `anilist` (see **Provider
  identity**). Optional; default off. Takes effect the next time
  the plugin is configured: the current host persists a save without
  rewiring the running process, so disable+enable the plugin (or restart
  the server) after changing this. Enabling before a token and username
  exist arms nothing until they arrive through a later configure.
- **`access_token`** — personal AniList API access token, pasted in by hand.
  Create one at [anilist.co/settings/developer](https://anilist.co/settings/developer).
  Phlix does **not** run an AniList OAuth flow. Optional; default unset
  (no AniList feature runs without it). Its at-rest form depends on
  `token_encryption_key` — see the backup warning below.
- **`token_encryption_key`** — the 32-byte key that lets this plugin read an
  encrypted `access_token`. Accepts raw 32 bytes, 64-char hex, or base64 of 32
  bytes; anything else is rejected with a warning and encryption stays off.
  Optional; default unset, which means plaintext at rest. Changing it orphans
  every envelope written under the old key, so rotate together with a fresh
  token paste. Generate one with `sodium_crypto_secretbox_keygen()` — never by
  hand; the code checks length and encoding, never entropy.
- **`username`** — your AniList account name. Sync pulls the lists of
  exactly this account, and every AniList feature needs it together with
  the access token: with either unset, nothing runs (enrichment included).
  Optional; default empty.
- **`sync_enabled`** — sync your watched status and episode progress with
  your AniList list. Optional; default on. Host requirement (local status
  write-back only): mapping AniList entries back to library items needs a
  `phlix-server` build carrying the metadata reverse-lookup hook (commit
  `bfd4af98`; no release tag through v1.2.3 includes it). On hosts without
  it the write-back is skipped with one warning logged per worker per enable
  cycle (not per entry), while episode progress, enrichment and matching keep
  working.
- **`sync_interval_minutes`** — how often to sync with AniList. Optional;
  default 60. Applies per worker process: each worker arms its own timer,
  but a per-tick `flock()` election (an OS file lock that picks one worker as
  this host's syncer) lets only one worker per host actually sync per tick
  (losers skip). **If the election path is unusable the tick fails open —
  every worker syncs — unless `PHLIX_ANILIST_ELECTION_FAIL_CLOSED=1` is set
  in the server's environment** (that variable accepts any value other than
  unset, empty, or `0`). An edit re-arms the live timer the next time the
  plugin is configured — the current host persists a save without rewiring,
  so disable+enable the plugin (or restart) for a changed interval to take
  effect. See **Election lock** below for the full operator rules.
- **`auto_match`** — auto-match anime to AniList entries using the item's
  MyAnimeList id (`mal_id`). Optional; default on. See **Where `mal_id`
  comes from** below for who populates that key.

> **⚠ Backup warning: what `access_token` holds at rest depends on `token_encryption_key`.**
>
> - **Key configured — encryption ON.** A token stored as a `v1:` envelope is
>   opened at configure() time by the estate's shared libsodium secretbox
>   cipher (`Phlix\Shared\Security\SodiumTokenCipher` — the same class the
>   sibling trakt/lastfm plugins and phlix-server use, so the envelope bytes
>   are interchangeable across them). A raw database backup then holds
>   ciphertext, not a working bearer credential.
> - **No key — the default, and the state of every install that predates this
>   release.** The cipher is strictly opt-in: a token you paste is persisted
>   verbatim, unencrypted, in the host's plugin-settings storage
>   (`plugins.settings_json`) and therefore **in every raw database backup and
>   dump**. Nothing is encrypted behind your back.
> - **Setting the key does not rewrite what is already stored.** This plugin
>   has no settings-write seam — the host persists exactly what the admin
>   submits — so a plaintext paste stays plaintext. To move a live install to
>   ciphertext at rest, generate a key, save it as `token_encryption_key`,
>   produce the envelope, and paste **that** into `access_token`:
>
>   ```bash
>   php -r '
>   $k = sodium_crypto_secretbox_keygen();
>   $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
>   echo "token_encryption_key: ", base64_encode($k), "\n",
>        "access_token: v1:", base64_encode($n . sodium_crypto_secretbox($argv[1], $n, $k)), "\n";
>   ' 'PASTE-YOUR-ANILIST-TOKEN'
>   ```
>
>   Both values go through the admin dialog like any other setting, and
>   `secret: true` masks them there and in logs. The `v1:` marker is what tells
>   the settings boundary a stored value is one of ours.
> - **Fail-soft migration.** A stored value WITHOUT the `v1:` marker is legacy
>   plaintext and passes through unchanged, so turning the cipher on never
>   locks an existing install out of its own token.
> - **An envelope that cannot be opened is refused, never replayed.** Wrong key
>   (a rotation), a foreign key or a corrupt payload fails CLOSED to
>   `has_token: false` with one warning per save naming the cause — dialing
>   ciphertext as `Authorization: Bearer …` would answer 401 forever with no
>   path back.
> - The token is never returned to the admin UI: the SPA projection carries no token
>   value — only a `has_token` boolean (a stored credential exists; see
>   `connection_failed` for live reachability) beside `enabled`, `username`,
>   `sync_enabled`, `sync_interval_minutes`, `auto_match`,
>   `connection_failed` and `wiring_degraded`.
> - The token never appears in logs, and neither does the key: it is read at
>   the settings boundary to build the cipher and is never projected to the SPA
>   or to any export shape. **Anyone with read access to the database or its
>   backups still holds whichever of the two you stored** — a plaintext token,
>   or a key that opens every envelope beside it — so protecting those backups
>   remains the operator's job. Encryption at rest raises the bar, it does not
>   remove it.

### States

The settings table says what the plugin *should* do; three runtime verdicts
say what it *is* doing. All three reach the admin SPA in the settings
projection (`has_token` beside `connection_failed` and `wiring_degraded`),
so "configured" and "connected" are separate facts on screen.

- **Sync gate — `syncGateOpen()`, open/closed.** **The gate is open only when
  both of its terms hold:** the full master gate `isConfigured()` (`enabled`
  on, `access_token` and `username` both set) AND the `sync_enabled`
  sub-toggle. Open arms the periodic sync timer; closed disarms it
  and drops the volatile backlog each chain answers to: the progress
  write-back queue drops on the full gate, while the enrichment queue
  answers to its own gate — master settings plus `auto_match` — and never
  reads `sync_enabled`, so with that sub-toggle alone off, enrichment keeps
  enqueuing and draining. The gate is re-read at every tick and at every
  page of a walk, so a mid-walk close (master switched off, token cleared)
  ends the walk at its next checkpoint.
- **Auth circuit — `connection_failed`.**
  - **Three consecutive refused answers trip the circuit.** Every answered
    HTTP 401/403 is counted, and the transport never retries a 401/403, so
    the streak means three separate requests the token was refused on, and
    one transient edge/proxy auth blip cannot latch it.
  - A non-auth failure (5xx, transport fault) resets the streak, since it
    proves nothing about the token, **but nothing un-latches a tripped
    circuit automatically.**
  - While tripped, outbound sync is suppressed: the periodic tick no-ops,
    both drain chains (enrichment backlog, progress write-back) end without
    re-arming and drop their queues, and the SPA reads
    `connection_failed: true` beside `has_token: true` — before the circuit,
    the UI reported the token's presence and never its verdict. The trip is
    announced **once** at warning level carrying the streak count; there is
    deliberately no per-tick re-announce.
  - **Recovery is operator action only:** a settings save that actually
    reaches configure() — configure() resets the circuit and the next dial
    re-proves the connection, and a save that did not fix the token simply
    re-trips after three more answered refusals — or a disable/enable cycle
    (fresh-cycle reset, re-proves from scratch). Today's host persists a save
    to the database without re-invoking configure(), so there the reset lands
    on the disable+enable or restart that rewires the plugin; on hosts that
    hot-apply saves, the save alone is enough. The suppression can never
    strand silently without an operator action being taken.
- **Wiring degraded — `wiring_degraded`.** The other way a fully configured
  plugin does nothing.
  - Set when enable-time wiring could not deliver a usable `ItemRepository`:
    the container entry **threw**, or it answered with a **foreign or absent
    instance**.
  - **Boot is never aborted** — one plugin's container gap must not take down
    all ~14 forked workers — but watchlist writes and id resolves go inert
    (null-skip) until a clean re-enable.
  - The miss is warned **once per worker boot** (never per skipped write) and
    projected as `wiring_degraded: true`.
  - A successfully wired enable clears it, as does disable's fresh-cycle
    reset; **a settings save deliberately does NOT** — saving cannot re-wire
    the container, and clearing there would lie about the wiring.

### Where `mal_id` comes from

Auto-match and the watchlist write-back resolve local items through the same
key: `mal_id`, the item's MyAnimeList id stored at the top level of its
`metadata_json`. The plugin never guesses it from titles. It arrives from
whoever seeds external ids into the library — importers and metadata
providers that carry MyAnimeList ids, including the sibling MyAnimeList
plugin, which stores `mal_id` for every item it enriches — and AniList
enrichment itself re-stamps the key from AniList's `idMal` cross-reference
once a match succeeds. A fresh library where nothing has ever supplied
`mal_id` maps nothing: auto-match logs a per-item debug miss and moves on,
and a list entry whose id finds no local row is skipped. If your library
carries no MyAnimeList ids, seed them first (for example by enriching with
the MyAnimeList plugin) or expect AniList matching and write-back to cover
only the items that already have the key.

### Election lock

The per-tick single-syncer election (see `sync_interval_minutes` above) lives
at `$(temp)/phlix-anilist-<uid>/phlix-anilist-sync-<sha256(username)>.lock`
(`<sha256(salt)>`-truncated segment appended to the directory name when
`PHLIX_ANILIST_LOCK_SALT` is set). Rules worth knowing as an operator:

- The directory is created `0700` owned by the server's user and lockfiles
  `0600`; the plugin refuses to flock a pre-existing file with foreign owner
  or unexpected mode and says so in the log.
  **Do not run several servers as *different* users expecting them to share
  one election — they will not.**
- Set `PHLIX_ANILIST_LOCK_SALT` (any high-entropy string; it adds an
  unpredictable segment to the lock path so no other local user can
  pre-plant the lockfile) **once** in
  the server's environment — e.g. a systemd `Environment=` line or
  `EnvironmentFile=` — **never per worker**: every forked worker must compute
  the same path, and a differing salt dissolves the election into full
  request multiplication.
- If the election cannot run (read-only temp dir, planted path), the default
  is **fail-open**: syncing continues (the feature is more important than
  the pacing) with a once-per-enable warning naming the directory. **To
  invert that policy — skip ticks rather than multiply requests — set
  `PHLIX_ANILIST_ELECTION_FAIL_CLOSED` to any value other than unset, empty,
  or `0` (e.g. `=1`).**
- The lockfile unlinks itself at every release that did not change the
  account mid-tick, and `onDisable()` sweeps residue: a running install
  leaves nothing behind in the temp dir between ticks.
  - Residue edge: a username reconfigured between acquire and release makes
    the release unlink the new name — and because `onDisable()` recomputes
    the lock path from the CURRENT settings, the sweep only names that new
    one; **the old lockfile lingers and is not covered by it**. Nothing ever
    names it again unless the account is reconfigured back, so the operator
    may remove it by hand; it is harmless once no election uses it).
  - A host running with systemd `PrivateTmp=true` keeps the whole directory
    in the unit's private namespace, which the kernel discards at stop; on a
    shared `/tmp` host an emptied `phlix-anilist-<uid>` directory may linger
    harmlessly and may be removed by the owner at any time.

## Uninstall & cleanup

Uninstalling from the admin UI (or
`php bin/phlix plugin:uninstall phlix-plugin-anilist`) removes
the plugin's `plugins` row and its `settings_json` — which contains the
`access_token` (plaintext, or a `v1:` envelope when encryption is on) and the
`token_encryption_key` beside it, so deleting the row deletes the stored
credential either way.
Three classes of data deliberately **survive** an uninstall:

- **The plugin-namespaced `anilist_*` keys the watchlist write-back stores
  in media items' `metadata_json`** — `anilist_id`, `anilist_status`,
  `anilist_score`, `anilist_score_format`, `anilist_progress`. These are
  plain item metadata, nothing on the host reads them once the plugin is
  gone, and the plugin never bulk-deletes library data. Removing them is a
  manual, per-item or `UPDATE`-level library cleanup decision for the host
  operator.
- **The host-canonical keys the enrichment gap-fill merge writes into the
  top level of `metadata_json`.** This is the larger footprint, and unlike
  the keys above it is made of the host's OWN names: `mal_id`,
  `title_romaji`, `title_english`, `title_native`, `description`,
  `average_score`, `popularity`, `favourites`, `genres`, `format`,
  `status`, `episodes`, `duration`, `chapters`, `volumes`, `season`,
  `season_year`, `cover_image_large`, `cover_image_extralarge`,
  `banner_image`, `start_date`, `end_date`, `next_airing_episode` (plus
  `anilist_id`, shared with the watchlist keys above). These ARE read by
  host code: the library's genre extraction consumes `genres`, feed and UI
  readers consume `description`, and `season` lands in the slot the
  scanner reads (numeric-guarded there today, so AniList's string value
  sits inert-but-present). The merge is gap-fill only — a key another
  provider already filled with a non-empty value is never overwritten —
  but whatever it does fill becomes permanent library data: AniList's
  `genres` or `description` landing where another provider left a gap
  survives the uninstall and keeps being read as if it came from the
  gap's own provider. The exact set of canonical keys the merge may write
  is pinned by `tests/Unit/AniListPersistenceTest.php`
  (`test_gap_fill_merge_writes_exactly_the_pinned_canonical_key_set`);
  change the projection and that pin fails, and this list must be kept
  current with it.
- **The election lock directory itself** — the private per-UID directory
  named in **Election lock** above: the lockfile self-unlinks at release,
  and `onDisable()` sweeps the whole residue set beside it — the shared
  per-account budget-slot ledger and the walk-watermark cursor file
  (S-anilist-015) — so a clean uninstall leaves at most an empty
  directory, subject to the same `PrivateTmp`/shared-`/tmp` disposition
  described there. If you configured `PHLIX_ANILIST_LOCK_SALT` in an
  environment file, that file is owner-managed and removed by you, not by
  the plugin.

## Troubleshooting

**A pasted token or username is refused ("dirty paste").**

- A trailing newline from a normal paste is trimmed and accepted. Anything
  still dirty after the trim — an interior space, a tab, a control or ANSI
  escape sequence carried along with the value — is refused at the plugin's
  parse boundary.
- **Refused does not mean unsaved:** the current host persists the submitted
  settings blob to `plugins.settings_json` *before* the plugin ever validates
  it, so the dirty value — control and escape sequences included, by this
  paragraph's own definition of dirty — IS at rest in the database and in
  every raw backup, exactly where the at-rest token notice under
  **Settings** above warns such values live. The cipher does not sanitize a
  dirty value either: an envelope is refused at load, never rewritten.
- What the refusal means is that at load time the plugin drops the value from
  its in-memory projection: it reports `has_token: false` (or an empty
  username) and runs unconfigured — sync stays off — until a clean value
  replaces the dirty one in the store. The admin UI keeps showing what you
  pasted precisely because it was stored.
- The refusal is announced once per save with a warning log line naming the
  refused field (`AniList: stored access_token refused at the settings
  boundary …`); the warning never echoes the value itself.
- Closing the at-rest half is a host-side gap this plugin cannot fix: the
  save path would have to sanitize before persist — reject dirty secrets at
  save, or strip control characters there — rather than trusting the plugin's
  load-time refusal to keep them out of the database.
- **Self-check:** re-paste the token from the developer page (not from a
  terminal or chat app that can inject characters), save, and confirm the
  warning is gone.

**Sync stopped working about a year after setup (expired token).**

- Phlix does not run AniList's OAuth flow and cannot renew anything: the
  personal access token you pasted is a static credential that AniList
  expires roughly one year after issue.
- When it dies, every AniList call starts failing and the plugin logs
  warnings such as `AniList: periodic sync failed` or
  `AniList: failed to sync status list` each tick, while the settings screen
  still shows the old (dead) token as configured.
- **Cure:** create a fresh token at
  [anilist.co/settings/developer](https://anilist.co/settings/developer),
  paste it into `access_token`, and save — then **disable + re-enable the
  plugin** (or restart the server): the current host persists a save without
  rewiring the running process. On that settings round-trip the plugin takes
  the new token, drops its cached client, and rebuilds on the next AniList
  call (on hosts that hot-apply saves, the save itself is enough).

**Rate limits (HTTP 429), the shared request budget, and give-up behavior.**

- AniList allows roughly **90 requests per minute per client** (the 60-second
  window divided into 90 slots), and any other service using the same AniList
  account shares that budget.
- Because every dial family — the enrichment drain, the progress write-back
  ladder, the watchlist walk, and the token-account check — runs in several
  forked workers, **no single family gets to spend the whole budget**: all of
  them pass through one shared request-budget ledger before dialing (a
  flock-guarded, username-keyed slot file beside the election lock). Each
  claim hands out the next slot — about 0.67 s after the previous grant — so
  the **total** dial rate of every chain on every worker of one account
  composes under the published ~90 req/min instead of each chain privately
  believing it owns that budget.
- **The ledger is per-host:** its slot file lives in this host's private temp
  directory, while AniList's budget belongs to the account — two Phlix hosts
  syncing the same AniList account run independent ledgers and together can
  dial at up to ~2 × 90 req/min. Nothing coordinates across hosts, so an
  account shared between hosts needs its `sync_interval_minutes` raised to
  absorb the multiplication.
- Election still narrows the walk itself: only one worker per host is elected
  (via `flock()` on the private election lockfile — see **Election lock**
  above) to run each sync tick, and the ledger is what keeps that elected
  worker's dials and every other chain's dials inside one shared allowance on
  this host.
- The per-chain intervals (`ENRICH_INTERVAL_SEC`, `PROGRESS_INTERVAL_SEC`, the
  0.7 s walk pacing) are **floors that compose UNDER the ledger**: a contended
  account stretches real spacing past the floors; it never shrinks it below
  them.
- If the ledger itself cannot run (an unwritable temp directory, a
  foreign-owned slot file), it is announced once per enable cycle and pacing
  falls back to the per-chain floors — degraded, honest, and louder than
  silent.

**A big walk finishes, across ticks.**

- The 0.7 s page-pacing floor is a cooperative yield only inside a live
  coroutine; on the shipped default transport (deadline-bounded blocking
  cURL, with no coroutine to hand back to) a page sleep is capped at 50 ms
  and the remainder is owed to the ledger.
- Rather than under-pay that debt page after page until a long walk crosses
  the 30 s starvation cap and aborts back to page 1, the walk **saves its
  page cursor and hands the owed page to the scheduler**: a one-shot tick
  fires once the booked slot comes due and resumes the SAME walk under the
  SAME delta watermark.
- So a watchlist far past the ~90 req/min allowance — thousands of entries,
  more than one status's 100-page cap — completes over a run of ticks instead
  of looping on the same truncated first page. Nothing is re-fetched and no
  entry is skipped: a resumed hop continues at the saved page, and the cursor
  advances only when every status ends on a short page.
- This is the walk-completion half the ~90 figure above promises; the
  repeat-walk cost for accounts over 5,000 entries per status is a separate
  concern tracked under `S-anilist-036` / `S-anilist-037`.

On top of the ledger, the transport retries a 429 response up to three times:

- It honors AniList's `Retry-After` when it is a real wait inside the **1–60 s
  ceiling**. Both RFC 7231 header forms are resolved against that ceiling: an
  HTTP-date is turned into its distance from now before the comparison, so a
  date-shaped ask is treated exactly like a numeric one.
- **A `Retry-After` above that 60 s ceiling is neither obeyed nor quietly
  shortened:** AniList's own limit windows are seconds-to-minutes short, so
  such a header is a broken proxy or a hostile answer, and the attempt is
  abandoned **loudly** with the same typed 429 error — the item's own
  throttled ladder re-dispatches it later, past the window the header named,
  instead of the transport silently fast-retrying two seconds after a server
  that asked for an hour.
- With no usable header the transport backs off exponentially (2 s, 4 s, 8 s).
- Each of these retry dials re-claims a slot from the shared request budget
  before it reaches the wire, so a 429 storm cannot spend past the account's
  composed allowance; if the ledger answers a pause at that instant, the retry
  hands the typed 429 back rather than burning the pause inside the request.
- **After the third retry the request gives up loudly, and the queued item
  behind it is NOT lost:** a failed enrichment or progress item is requeued at
  the head of its backlog for a bounded number of retries (three dialed
  failures, with backoff), and only then dropped with a warning that names the
  item. Budget pauses never bill an attempt — starvation only pauses chains.
  No sync is marked successful on a given-up request.
- If 429s persist, raise `sync_interval_minutes` and check what else is
  dialing AniList with the same token.

**What a big account costs locally, and what is still owed.**

- The budget above is about outbound AniList requests; the walk also dials
  the host's local library. Its reverse lookup (media-list entry → local item
  by `mal_id`) rides a host seam that today's phlix-server does not have: the
  batch set-lookup `findManyByMetadataField()` is **requested of the server**
  and tracked as `S-anilist-036`.
- Until it lands, the plugin answers each walk page through the single-value
  API — and that query is an unindexed `JSON_EXTRACT` full-table scan. To
  keep one page from costing 50 of them, the fallback is capped at **20
  distinct ids per page**: entries past the cap are skipped for that page (the
  same skip a genuine miss produces) and the first overflow is logged once per
  worker as `AniList: per-id metadata fallback hit its per-page cap`. So a
  50-entry page costs at most 20 local scans instead of 50, and repeated ids
  inside a page cost zero.
- **That cap is a throttle, not a cure.** The other half of the finding is the
  walk cap: `MAX_SYNC_PAGES` × `SYNC_PAGE_SIZE` = 100 × 50 = **5,000 entries
  per status**, and the delta watermark advances only when a status finishes
  on a short page.
- An account with more than 5,000 entries in any one status is therefore
  forever "partial": its watermark never moves, so **every sync interval
  repeats the full capped walk** — up to 500 AniList requests plus up to
  10,000 local scans (5 statuses × 100 pages × the 20-id fallback cap) per
  tick, recurring, with removed-entry convergence never firing.
- **Raising the plugin's caps does not fix this;** the fix is the server-side
  seam and the indexed `mal_id` column behind it (`S-anilist-036`), after
  which a page is one indexed query and the fallback cap stops applying. If
  you are on such an account, the visible symptoms are a sync log that never
  reports a completed walk for that status and the fallback-cap warning above.

**Configured but nothing syncs — check the auth circuit.**
If the admin screen shows `has_token: true` yet no watchlist sync, no
enrichment and no progress write-back runs, the plugin is probably healthy
by its settings and suppressed by a runtime verdict (see **States** above).
Two greps tell you which:

- `AniList: connection failed — token refused on` — the auth circuit tripped:
  the bearer was refused on 3 consecutive answered requests (HTTP 401/403)
  and outbound sync is suppressed until you act. The full line names the
  streak count and ends `…outbound sync is suppressed until the access
  token or plugin settings are updated`. Nothing re-dials the dead token
  while latched, so there is exactly ONE such line per trip — its absence
  plus a dead sync is not evidence the circuit is fine. Cure: paste a
  fresh token and save, then **disable + re-enable the plugin** (or
  restart the server): the latch clears only when configure() actually
  runs, and today's host re-invokes configure() at wire/enable time, not
  on a save — on hosts that hot-apply saves, the save itself is enough.
  A bare re-save without a re-enable leaves the latch tripped on today's
  host. If the token is still refused after that, the circuit re-trips
  after three more answered refusals and the same line appears again,
  counted.
- `AniList: enable-time wiring` — wiring degraded: the last enable could
  not obtain a usable `ItemRepository` from the container (the line says
  `degraded — container returned no usable ItemRepository` for a
  foreign/absent instance, or `failed` when the container entry threw).
  Settings are fine; the host's wiring is not. Cure: fix the host-side
  container gap and disable + re-enable the plugin; the flag clears on the
  next cleanly wired enable.

Both states also ship to the SPA as `connection_failed` /
`wiring_degraded` beside `has_token`, so the screen distinguishes "token
refused" and "repository never wired" from "connected".

**The queues are volatile, best-effort backlogs (read this before
auditing a missed sync).** Both backlogs live in process memory only:

- disabling the plugin or a settings round-trip that closes its gate
  clears the backlog — queued items are dropped, not persisted;
- the enrichment backlog is capped (`MAX_ENRICH_QUEUE`): additions beyond
  the cap are dropped with a warning, and the same shape holds for the
  progress queue (`MAX_PROGRESS_QUEUE`);
- the pending IDs are themselves the queue (a key-set, not a list): an
  item already awaiting enrichment is never enqueued a second time, so a
  repeated library event cannot stack duplicate dials on one item, and
  each drain pop is O(1) rather than a re-indexing shift. An item enriched
  and later re-added starts a fresh slot;
  an item that still carries an `anilist_id` when its drain turn comes
  skips the network dial entirely (the already-enriched pre-check);
- a server restart loses everything still queued — nothing converges
  missed items retroactively. Playback stops and library events re-enter
  the queue when they next fire, and that re-entry is the ONLY
  re-convergence path: a lost progress write-back lands again on the
  series' next stop (the newest episode wins when it does). The periodic
  watchlist sync does not repair a lost write-back — it only PULLS
  AniList's state into Phlix — and a walk that runs before that next stop
  can temporarily overwrite local progress with the staler remote value.

The requeue-on-failure law above covers failures WITHIN a running
process's lifetime; across restarts and disables, the semantics stay
best-effort by design (the [CHANGELOG](CHANGELOG.md) documents this
trade-off explicitly rather than leaving it as an accident).

## Glossary

Terms and environment knobs used in the operator sections above:

- **`PHLIX_ANILIST_LOCK_SALT`:** environment variable that adds an
  unpredictable segment to the election-lock path so no other local user can
  pre-plant the lockfile. Set it **once** for the whole host process tree
  (e.g. a systemd `Environment=` line), never per worker.
- **`PHLIX_ANILIST_ELECTION_FAIL_CLOSED`:** environment variable that
  inverts the election's fail-open default: when set (any value other than
  unset, empty, or `0`) an unusable lock path makes every worker **skip** the
  tick instead of all of them syncing unsynchronized.
- **`flock()`:** an advisory OS file lock. The plugin takes it on a private
  lockfile so exactly one forked worker per host wins each sync tick (the
  "election"); losers skip that tick.
- **`mal_id`:** an item's MyAnimeList id, stored at the top level of its
  `metadata_json`. The plugin uses it (never a title guess) to map AniList
  entries to local library items — see **Where `mal_id` comes from**.
- **bearer token:** the AniList access token sent in the
  `Authorization: Bearer …` header on every API call; AniList checks it to
  identify the account. Anyone holding it can act as that account, which is
  why the at-rest token notice above matters.
- **election lock:** the per-tick single-syncer lock described in
  **Election lock**; the shared request-budget ledger file lives beside it.
- **delta watermark:** the saved "how far this account has been synced"
  cursor a watchlist walk advances; it only moves when a status finishes on a
  short page.
- **drain:** a background chain that works a volatile in-memory queue (the
  enrichment backlog, the progress write-back queue) a little at a time on a
  timer.
- **SPA:** the Phlix admin single-page app that renders the plugin's settings
  projection (`has_token`, `connection_failed`, `wiring_degraded`, …).
- **`PrivateTmp`:** a systemd unit setting that gives the service a private
  `/tmp` namespace the kernel discards when the unit stops, so the lock
  directory leaves nothing on a shared filesystem.

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse src tests --level=9
vendor/bin/phpcs src --standard=PSR12
vendor/bin/phpcs tests --standard=phpcs-tests.xml
php scripts/security-audit-check.php
```

The entry class is `Phlix\Plugins\Metadata\AniList\AniListPlugin` (implements
`Phlix\Shared\Plugin\LifecycleInterface` and
`Phlix\Shared\Plugin\ConfigurableInterface`). It runs inside a Phlix server host,
which provides the playback/library services at runtime.

## Attribution & AniList terms

AniList is a trademark of its owners. This plugin is an independent consumer
of the public AniList GraphQL API — not an official client, and not
affiliated with or endorsed by AniList. Titles, descriptions, cover images,
scores, and list statuses stored by enrichment are user-curated data
provided by AniList, and their display and caching are governed by AniList's
own terms of service and API usage rules. Those terms are not vendored here
and can change at any time: review the current ones on the AniList site
before deploying, and honor whatever attribution AniList requires for
data you show. Checking the live terms is an operator task, not something
this plugin can attest to.

## License

MIT — see [LICENSE](LICENSE).
