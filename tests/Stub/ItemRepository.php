<?php

/**
 * Analysis-only stub for the host-supplied library ItemRepository.
 *
 * PHPStan loads this via phpstan.neon bootstrapFiles so the plugin's src/
 * can be analysed at level 9: the real class lives in phlix-server
 * (src/Media/Library/ItemRepository.php) and is only present at runtime
 * inside a host worker, never in this plugin's vendor tree. The method
 * surface mirrors the contract this plugin consumes; `update()` takes the
 * host's column => value map (metadata travels as the decoded blob under
 * `metadata_json`), and `findById()`/`findByMetadataField()` return the
 * host's hydrated row (JSON blob decoded into the `metadata` key).
 * findByMetadataField() exists on host master (bfd4af98) but not in the
 * v1.2.x release tags — the plugin therefore calls it behind a runtime
 * method_exists() guard, which this mirror intentionally does NOT model
 * (analysis sees the modern host; the guard is a deploy-matrix concern).
 * findManyByMetadataField() is NOT on host master at all: it is the set
 * seam REQUESTED of phlix-server by S-anilist-16, mirrored here so the
 * batch arm is analysable; the plugin only dials it behind its own
 * method_exists() probe and today's hosts take the per-id fallback.
 * The public recording props below mirror the runtime SPY surface from
 * tests/bootstrap.php so the tests tree analyses honestly.
 *
 * This file is deliberately NOT composer-autoloaded (tests/Stub/ has no
 * psr-4 mapping) so it can never collide with the host class or with the
 * runtime stubs in tests/bootstrap.php.
 *
 * @see https://github.com/detain/phlix-server src/Media/Library/ItemRepository.php
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Media\Library;

class ItemRepository
{
    /**
     * Test-facing recording surface, NOT part of the host contract.
     *
     * The runtime class behind this alias (tests/bootstrap.php
     * ItemRepositoryStub) is a recording spy: tests seed `rows` and inspect
     * the call log. PHPStan analyses the tests against THIS mirror, so the
     * spy's public props must appear here too or every `$repo->rows[...]`
     * read fails as property.notFound. The drift guard
     * (tests/Unit/AniListStubDriftTest) pins this surface against the
     * runtime spy so the two can never diverge silently.
     */

    /** @var array<string, array<string, mixed>> id => hydrated row */
    public array $rows = [];

    /** @var list<array{id: string, data: array<string, mixed>}> */
    public array $updateCalls = [];

    /** @var list<array{field: string, value: mixed}> */
    public array $byMetadataCalls = [];

    /** @var list<array{field: string, values: list<mixed>}> */
    public array $byMetadataSetCalls = [];

    /** @var list<string> IDs whose update() should throw (simulated fault). */
    public array $failIds = [];

    /** @var list<string> IDs whose findById() should throw (host PDO fault). */
    public array $findFailIds = [];

    /**
     * @return array<string, mixed>|null
     */
    public function findById(string $id): ?array
    {
        throw new \LogicException('PHPStan analysis-only stub; never called at runtime.');
    }

    /**
     * @param mixed $value
     *
     * @return array<string, mixed>|null
     */
    public function findByMetadataField(string $field, $value): ?array
    {
        throw new \LogicException('PHPStan analysis-only stub; never called at runtime.');
    }

    /**
     * @param list<mixed> $values
     *
     * @return list<array<string, mixed>>
     */
    public function findManyByMetadataField(string $field, array $values): array
    {
        throw new \LogicException('PHPStan analysis-only stub; never called at runtime.');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(string $id, array $data): void
    {
        throw new \LogicException('PHPStan analysis-only stub; never called at runtime.');
    }
}
