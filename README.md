# phlix-plugin-anilist

[![tests](https://github.com/detain/phlix-plugin-anilist/actions/workflows/test.yml/badge.svg)](https://github.com/detain/phlix-plugin-anilist/actions/workflows/test.yml)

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
  `bfd4af98`, and no server release tag through v1.2.3 carries it. Release
  hosts without the hook skip the write-back entirely: the plugin logs a
  single warning per worker when the skip first fires (once per host, not
  once per entry) and stays in that mode until the host ships `bfd4af98`.
  Enrichment and progress sync are unaffected.
- **Episode progress** — tracks which episodes you've completed for each series.
- **Average score & favourites** — surfaces AniList average scores and the community favourites count (how many AniList users favourited a title).

It subscribes to `phlix.library.item.added` (throttled background enrichment)
and `phlix.playback.stopped` (episode progress sync). Every AniList feature —
the metadata lookups included — requires both the access token and the AniList
username to be configured: with either one missing, nothing runs (see Settings
below). The master toggle gates every AniList path on top of that: with it off
no periodic sync timer is even armed, and sync ticks already in flight refuse
to run — the event-driven features (enrichment and progress write-back) and
the host-armed list sync behave the same way.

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

| Setting | Type | Required | Secret | Tier | Default | Description |
|---|---|---|---|---|---|---|
| `enabled` | boolean | No | No | `standard` | `false` | Master on/off for AniList sync/matching. |
| `access_token` | string | No | Yes | `standard` | `null` | Personal AniList API access token, pasted in by hand. Create one at [anilist.co/settings/developer](https://anilist.co/settings/developer). Phlix does **not** run an AniList OAuth flow. |
| `username` | string | No | No | `standard` | `""` | Your AniList username. Every AniList feature requires it together with the access token: nothing runs (enrichment included) until both are set. The lists it pulls during sync are addressed by it. |
| `sync_enabled` | boolean | No | No | `advanced` | `true` | Sync your watched status and episode progress with your AniList list. |
| `sync_interval_minutes` | integer | No | No | `advanced` | `60` | How often to sync with AniList — **per worker process**. The host runs a pool of resident workers (~14) and each arms its own sync timer; each tick elects a single syncer per host via a non-blocking `flock()` on a per-user lockfile in the system temp dir (workers that lose the election skip the tick), and the winner paces its watchlist page-walk at 0.7 s per page. |
| `auto_match` | boolean | No | No | `advanced` | `true` | Auto-match anime to AniList entries using the item's MyAnimeList id (mal_id). |

> **`access_token` is stored in plaintext at rest.** The token you paste above
> is persisted verbatim, unencrypted, in the host's plugin-settings storage
> (`plugins.settings_json`) and therefore in every raw database backup and
> dump — this plugin does not encrypt it. It is never returned to the admin
> UI (the SPA projection carries only a `has_token` boolean) and never
> appears in logs, but anyone with read access to the database or its
> backups holds a working bearer credential, so protect those accordingly.
> Encrypting it at rest — precedent: the sibling trakt plugin's
> `SodiumTokenCipher`, keyed by its `token_encryption_key` setting — is an
> open owner decision for this plugin.

## Development

```bash
composer install
vendor/bin/phpunit
vendor/bin/phpstan analyse src --level=9
vendor/bin/phpcs src --standard=PSR12
php scripts/security-audit-check.php
```

The entry class is `Phlix\Plugins\Metadata\AniList\AniListPlugin` (implements
`Phlix\Shared\Plugin\LifecycleInterface` and
`Phlix\Shared\Plugin\ConfigurableInterface`). It runs inside a Phlix server host,
which provides the playback/library services at runtime.

## License

MIT — see [LICENSE](LICENSE).
