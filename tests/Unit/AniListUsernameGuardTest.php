<?php

/**
 * Consequence tests for ANL-5: the admin-supplied AniList username is
 * guarded at the settings parse boundary and scrubbed + capped before it
 * is projected into a log context.
 *
 * Laws pinned here:
 * 1. AniListSettings::fromArray() trims the username (paste whitespace) and
 *    refuses — fails CLOSED to "" (unconfigured) — any value that is not
 *    short printable ASCII: control bytes, CR/LF log-forging payloads,
 *    bidi overrides, interior spaces, and floods never get stored;
 * 2. every sync log line that carries the username (start, completed,
 *    per-status failure, pagination cap) projects it through the scrub +
 *    cap helpers, so even a direct-construction consumer that skips the
 *    parse boundary cannot forge or flood a log line;
 * 3. (phlix-anilist-038) the AniListApi public surface admits a username
 *    ONLY through the settings boundary's own shape: a direct construction
 *    of the client can no longer push any string into the GraphQL list
 *    query's `userName` variable — dirty values are refused loudly before
 *    anything is dispatched, the same fail-law posture as the bearer-token
 *    header guard (sanitize-and-compare, never a private copy of the
 *    pattern; "" stays the documented no-username arm);
 * 4. (phlix-anilist-022) a stored username must also ADDRESS THE TOKEN'S
 *    OWN ACCOUNT before any sync path runs: list reads follow the typed
 *    userName argument (any token reads any public list) while
 *    SaveMediaListEntry writes follow the token owner, so a typo'd/foreign
 *    name is split-brain — a stranger's list pulled into the local library
 *    while the real account silently absorbs progress. The guard asks the
 *    Viewer root field once per client generation (selection pinned against
 *    the recorded live introspection in tests/Fixtures/), compares
 *    case-insensitively (upstream userName resolution is case-insensitive,
 *    so refusing casing drift would block a working setup), and REFUSES
 *    both the watchlist walk and the progress write-back on disagreement,
 *    on an unanswerable check, and on transport failure — a hiccup is
 *    retried on the next path, never laundered into a pass.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Media\Library\ItemRepository;
use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\AniListApiException;
use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

final class AniListUsernameGuardTest extends TestCase
{
    // ------------------------------------------------------------------
    // Law 1: parse-boundary guard.
    // ------------------------------------------------------------------

    public function test_pasted_username_is_trimmed_of_paste_whitespace(): void
    {
        $settings = AniListSettings::fromArray(['access_token' => 'tok', 'username' => "  animefan\n"]);

        $this->assertSame('animefan', $settings->username, 'paste-time whitespace is trimmed, not fatal');
        $this->assertTrue($settings->isConfigured());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dirtyUsernames(): array
    {
        return [
            'CRLF log forge' => ["joe\r\n[CRITICAL] forged line"],
            'lone LF' => ["joe\nforged"],
            'NUL byte' => ["jo\x00e"],
            'ANSI escape' => ["\x1B[31mjoe"],
            'bidi override' => ["joe\u{202E}eoj"],
            'interior space' => ['joe smith'],
            'non-ASCII' => ['jöe'],
            'flood' => [str_repeat('a', 65)],
        ];
    }

    #[DataProvider('dirtyUsernames')]
    public function test_a_dirty_username_never_stores(string $dirty): void
    {
        $settings = AniListSettings::fromArray(['access_token' => 'tok', 'username' => $dirty]);

        $this->assertSame('', $settings->username, 'a dirty username fails closed to unset');
        $this->assertFalse($settings->isConfigured(), 'a dirty username must not count as configured');
    }

    public function test_a_clean_username_round_trips_unchanged(): void
    {
        $name = str_repeat('a', 63) . 'Z';
        foreach (['animefan', 'Joe_Huss-99', $name] as $clean) {
            $settings = AniListSettings::fromArray(['username' => $clean]);

            $this->assertSame($clean, $settings->username, 'the guard must not alter valid usernames');
            $this->assertSame($clean, $settings->toArray()['username']);
        }
    }

    public function test_a_non_string_username_falls_back_to_unset(): void
    {
        foreach ([null, 42, ['joe'], true] as $raw) {
            $this->assertSame('', AniListSettings::fromArray(['username' => $raw])->username);
        }
    }

    // ------------------------------------------------------------------
    // Law 3 (phlix-anilist-038): the client's public list API refuses a
    // dirty username at admission — the bearer value got a fail-loud
    // header-site guard, the list name got none, so a direct construction
    // of AniListApi could push any string into the GraphQL `userName`
    // variable. The refusal mirrors the token law: loud, before dispatch,
    // no echo of the raw value; admission consults the settings boundary
    // itself (sanitize-and-compare), never a private copy of the pattern.
    // ------------------------------------------------------------------

    #[DataProvider('dirtyUsernames')]
    public function test_the_public_list_api_refuses_a_dirty_username_before_dispatch(string $dirty): void
    {
        $http = new UsernameGuardCapturingHttp();
        $api = new AniListApi($http, 'tok', new NullLogger());

        foreach (['getUserAnimeList', 'getUserMangaList'] as $method) {
            try {
                $api->{$method}($dirty);
                $this->fail("AniListApi::{$method} must refuse a dirty username");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('printable ASCII', $e->getMessage());
                $this->assertStringNotContainsString(
                    $dirty,
                    $e->getMessage(),
                    'the refusal must not echo a control-bearing value into log lines'
                );
            }
        }

        $this->assertFalse($http->dispatched, 'a refused username must not reach the network');
    }

    public function test_the_public_list_api_admits_clean_usernames_verbatim(): void
    {
        $http = new UsernameGuardCapturingHttp();
        $api = new AniListApi($http, 'tok', new NullLogger());

        $clean = ['animefan', 'Joe_Huss-99', str_repeat('a', 64)];
        foreach ($clean as $username) {
            $api->getUserAnimeList($username);
            $this->assertTrue($http->dispatched, "clean username '{$username}' must be dispatched");
            $this->assertSame($username, $http->lastVariables['userName'] ?? null);

            $http->dispatched = false;
            $api->getUserMangaList($username);
            $this->assertTrue($http->dispatched, "clean username '{$username}' must be dispatched");
            $this->assertSame($username, $http->lastVariables['userName']);
        }
    }

    public function test_the_empty_username_stays_the_documented_no_username_arm(): void
    {
        // The settings law treats "" as unset (isConfigured() gates it out of
        // every plugin path); rejecting it at the client would turn today's
        // upstream-answered empty page into a new exception. It must still
        // ride, unqueried.
        $http = new UsernameGuardCapturingHttp();
        $api = new AniListApi($http, 'tok', new NullLogger());

        $api->getUserAnimeList('');

        $this->assertTrue($http->dispatched);
        $this->assertSame('', $http->lastVariables['userName'] ?? 'MISSING');
    }

    public function test_username_admission_consults_the_settings_boundary_not_a_private_copy(): void
    {
        // SSOT pin mirroring the token law's testHeaderSiteAndSettingsShareOnePredicate:
        // the client decides admission through AniListSettings' own parse
        // boundary, so the accepted shape cannot drift between storage and query.
        $source = (string) file_get_contents(__DIR__ . '/../../src/AniListApi.php');

        $this->assertStringContainsString('AniListSettings::fromArray([\'username\' => $username])', $source);
        $this->assertDoesNotMatchRegularExpression('/\\\\x21-\\\\x7E/', $source, 'no private copy of the pattern in the client');
    }

    // ------------------------------------------------------------------
    // Law 2: sync log projections are scrubbed + capped.
    // ------------------------------------------------------------------

    public function test_sync_start_and_completed_logs_scrub_and_cap_the_username(): void
    {
        $dirty = "joe\r\n[CRITICAL] forged\u{202E}" . str_repeat('x', 400);
        $logger = new UsernameGuardRecordingLogger();
        $plugin = $this->makePlugin($dirty, $logger, $this->listApi(fail: false, viewerName: $dirty));

        $this->invoke($plugin, 'syncWatchlistFromAniList');

        foreach (['AniList: starting watchlist sync', 'AniList: watchlist sync completed'] as $message) {
            $this->assertCleanProjection($logger->contextFor($message)['username']);
        }
    }

    public function test_status_list_failure_log_scrubs_and_caps_the_username(): void
    {
        $dirty = "joe\nforged\x1B[31m" . str_repeat('y', 400);
        $logger = new UsernameGuardRecordingLogger();
        $plugin = $this->makePlugin($dirty, $logger, $this->listApi(fail: true));

        $this->invoke($plugin, 'syncStatusList', $dirty, 'CURRENT');

        $this->assertCleanProjection($logger->contextFor('AniList: failed to sync status list')['username']);
    }

    public function test_pagination_cap_log_scrubs_and_caps_the_username(): void
    {
        $dirty = "joe\r\nforged\u{2066}" . str_repeat('z', 400);
        $logger = new UsernameGuardRecordingLogger();
        $plugin = $this->makePlugin($dirty, $logger, $this->listApi(fail: false, fullPages: true));

        $this->invoke($plugin, 'syncStatusList', $dirty, 'CURRENT');

        $this->assertCleanProjection(
            $logger->contextFor('AniList: status list hit the pagination cap')['username']
        );
    }

    public function test_a_clean_username_logs_verbatim(): void
    {
        $logger = new UsernameGuardRecordingLogger();
        $plugin = $this->makePlugin('animefan', $logger, $this->listApi(fail: false));

        $this->invoke($plugin, 'syncWatchlistFromAniList');

        $this->assertSame('animefan', $logger->contextFor('AniList: starting watchlist sync')['username']);
    }

    // ------------------------------------------------------------------
    // Law 4 (phlix-anilist-022): the Viewer-side pairing check. Selection
    // descended from the recorded live introspection; every disagreement or
    // unanswerable check refuses the sync path; confirmations are latched
    // for the client generation and dropped with it.
    // ------------------------------------------------------------------

    public function test_the_client_viewer_query_descends_the_recorded_live_schema(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/Fixtures/anilist-viewer-schema.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertIsArray($fixture);

        // The recorded answer: Viewer is the nullable User OBJECT; the two
        // members the guard consumes are non-null scalars. If upstream ever
        // drifts this shape, this pin reddens before the guard can silently
        // misread the response.
        $viewerField = $this->field($this->typeFields($fixture, 'Query'), 'Viewer');
        $viewerType = $this->shape($viewerField['type'] ?? null, 'Query.Viewer type node');
        $this->assertSame('OBJECT', $viewerType['kind'] ?? null, 'Query.Viewer must stay the User OBJECT');
        $this->assertSame('User', $viewerType['name'] ?? null);
        foreach (['id' => 'Int', 'name' => 'String'] as $member => $scalar) {
            $userField = $this->field($this->typeFields($fixture, 'User'), $member);
            $userType = $this->shape($userField['type'] ?? null, "User.{$member} type node");
            $this->assertSame(
                'NON_NULL',
                $userType['kind'] ?? null,
                "User.{$member} must stay non-null for the guard to read it"
            );
            $ofType = $this->shape($userType['ofType'] ?? null, "User.{$member} ofType node");
            $this->assertSame($scalar, $ofType['name'] ?? null);
        }

        $userFields = $this->fieldNames($this->typeFields($fixture, 'User'));
        $this->assertContains('id', $userFields);
        $this->assertContains('name', $userFields);

        $http = new UsernameGuardCapturingHttp();
        $api = new AniListApi($http, 'tok', new NullLogger());
        $this->assertNull($api->viewer(), 'the empty double answer reads as "no viewer"');

        $this->assertSame(
            [],
            $http->lastVariables,
            'the Viewer answer follows the token; there is no username variable to spoof'
        );
        $this->assertSame('Bearer tok', $http->lastHeaders['Authorization'] ?? null);
        $matched = preg_match('/\bquery\s+Viewer\s*\{\s*Viewer\s*\{\s*([^{}]*)\}\s*\}/', $http->lastQuery, $match);
        $this->assertSame(1, $matched, 'the client must keep selecting exactly Viewer { id name }');

        $selected = preg_split('/\s+/', trim($match[1])) ?: [];
        foreach ($selected as $member) {
            $this->assertContains(
                $member,
                $userFields,
                "selection member '{$member}' must exist on the recorded User type"
            );
        }
        foreach (['id', 'name'] as $member) {
            $this->assertContains($member, $selected, "the guard consumes '{$member}'; it must stay selected");
        }
    }

    public function test_viewer_narrows_every_non_answer_to_null(): void
    {
        $answers = [
            'authenticated fragment' => [
                ['data' => ['Viewer' => ['id' => 7, 'name' => 'AnimeFan']]],
                ['id' => 7, 'name' => 'AnimeFan'],
            ],
            'unauthenticated null' => [['data' => ['Viewer' => null]], null],
            'absent Viewer key' => [['data' => []], null],
            'junk fragment' => [['data' => ['Viewer' => 'AnimeFan']], null],
            'no data at all' => [[], null],
        ];
        foreach ($answers as $case => [$response, $expected]) {
            $api = new AniListApi(new UsernameGuardRespondingHttp($response), 'tok', new NullLogger());
            $this->assertSame($expected, $api->viewer(), $case);
        }
    }

    public function test_viewer_transport_and_api_failures_propagate_for_the_guard_to_refuse(): void
    {
        $api = new AniListApi(
            new UsernameGuardRespondingHttp(['errors' => [['message' => 'Something went wrong']]]),
            'tok',
            new NullLogger()
        );
        $this->expectException(AniListApiException::class);
        $api->viewer();
    }

    public function test_watchlist_sync_refuses_when_the_username_addresses_a_different_account(): void
    {
        $logger = new UsernameGuardRecordingLogger();
        $api = $this->listApi(fail: false, viewerName: 'someone-else');
        $plugin = $this->makePlugin('animefan', $logger, $api);

        $this->invoke($plugin, 'syncWatchlistFromAniList');

        $this->assertSame(1, $api->viewerCalls);
        $this->assertSame(0, $api->listCalls, 'a stranger\'s list must never be pulled into the local library');
        $refusal = $this->recordWith($logger, 'does not address the token account');
        $this->assertNotNull($refusal);
        $this->assertSame('error', $refusal['level'], 'split-brain config is loud, not a shrug');
        $this->assertSame('animefan', $refusal['context']['configured_username']);
        $this->assertSame('someone-else', $refusal['context']['token_account_username']);
        $this->assertSame(7, $refusal['context']['token_account_id']);
        $this->assertNull($this->recordWith($logger, 'starting watchlist sync'));

        // Refused, not latched: the next path re-proves instead of trusting a
        // forgotten answer — the config may have been fixed in between.
        $this->invoke($plugin, 'syncWatchlistFromAniList');
        $this->assertSame(2, $api->viewerCalls);
        $this->assertSame(0, $api->listCalls);
    }

    public function test_watchlist_sync_walks_after_confirmation_and_never_re_dials(): void
    {
        $logger = new UsernameGuardRecordingLogger();
        $api = $this->listApi(fail: false, viewerName: 'animefan');
        $plugin = $this->makePlugin('animefan', $logger, $api);

        $this->invoke($plugin, 'syncWatchlistFromAniList');
        $this->invoke($plugin, 'syncWatchlistFromAniList');

        $this->assertSame(1, $api->viewerCalls, 'the check is one-time per client generation, not per walk');
        $this->assertSame(10, $api->listCalls, 'both walks ran: 5 statuses each after the single confirmation');
        $this->assertNull($this->recordWith($logger, 'does not address the token account'));
        $this->assertNotNull($this->recordWith($logger, 'starting watchlist sync'));
    }

    public function test_the_pairing_check_is_case_insensitive(): void
    {
        // Upstream resolves the userName list argument case-insensitively, so
        // casing drift describes the SAME account; refusing it would break a
        // working setup without preventing any split-brain.
        $api = $this->listApi(fail: false, viewerName: 'AnimeFan');
        $plugin = $this->makePlugin('animefan', new UsernameGuardRecordingLogger(), $api);

        $this->invoke($plugin, 'syncWatchlistFromAniList');

        $this->assertSame(1, $api->viewerCalls);
        $this->assertSame(5, $api->listCalls, 'a casing-only difference proceeds');
    }

    public function test_watchlist_sync_refuses_when_the_check_cannot_run(): void
    {
        $logger = new UsernameGuardRecordingLogger();
        $api = $this->listApi(fail: false, viewerThrows: true);
        $plugin = $this->makePlugin('animefan', $logger, $api);

        $this->invoke($plugin, 'syncWatchlistFromAniList');

        $this->assertSame(0, $api->listCalls, 'a transport hiccup is never laundered into a pass');
        $refusal = $this->recordWith($logger, 'token-account check could not run');
        $this->assertNotNull($refusal);
        $this->assertSame('warning', $refusal['level']);
        $error = $refusal['context']['error'] ?? null;
        if (!is_string($error)) {
            $this->fail('the refusal context must carry a string error');
        }

        $this->assertStringContainsString('token-account check failed', $error);
    }

    public function test_watchlist_sync_refuses_an_unauthenticated_token(): void
    {
        $logger = new UsernameGuardRecordingLogger();
        $api = $this->listApi(fail: false, viewerName: null);
        $plugin = $this->makePlugin('animefan', $logger, $api);

        $this->invoke($plugin, 'syncWatchlistFromAniList');

        $this->assertSame(1, $api->viewerCalls);
        $this->assertSame(0, $api->listCalls);
        $refusal = $this->recordWith($logger, 'no viewer account');
        $this->assertNotNull($refusal);
        $this->assertSame('warning', $refusal['level']);
        $this->assertSame('animefan', $refusal['context']['username'], 'the refusal names what could not be confirmed');
    }

    public function test_progress_write_back_refuses_on_a_mismatched_account(): void
    {
        $logger = new UsernameGuardRecordingLogger();
        $api = $this->progressApi(viewerName: 'someone-else');
        $plugin = $this->makePlugin('animefan', $logger, $api);

        $this->invoke($plugin, 'syncProgressToAniList', 42, 7);

        // The mirror half of the split-brain: writes ride the token OWNER, so
        // a mismatched config would silently progress a stranger-owned list.
        $this->assertSame(0, $api->probeCalls);
        $this->assertSame(0, $api->saveCalls);
        $this->assertNotNull($this->recordWith($logger, 'does not address the token account'));
    }

    public function test_progress_write_back_proceeds_after_confirmation(): void
    {
        $logger = new UsernameGuardRecordingLogger();
        $api = $this->progressApi(viewerName: 'AnimeFan');
        $plugin = $this->makePlugin('animefan', $logger, $api);

        $this->invoke($plugin, 'syncProgressToAniList', 42, 7);

        $this->assertSame(1, $api->probeCalls);
        $this->assertSame(1, $api->saveCalls);
        $this->assertNull($this->recordWith($logger, 'does not address the token account'));
    }

    public function test_a_new_client_generation_drops_the_confirmation(): void
    {
        $api = $this->listApi(fail: false, viewerName: 'animefan');
        $plugin = $this->makePlugin('animefan', new UsernameGuardRecordingLogger(), $api);

        $this->invoke($plugin, 'syncWatchlistFromAniList');
        $this->assertTrue($this->prop($plugin, 'viewerVerified'), 'a confirmed pairing latches for the generation');

        $plugin->configure(['enabled' => false, 'access_token' => 'tok', 'username' => 'animefan']);
        $this->assertFalse($this->prop($plugin, 'viewerVerified'), 'reconfiguration drops the old token/name pairing');

        $fresh = $this->listApi(fail: false, viewerName: 'animefan');
        $this->setProp($plugin, 'api', $fresh);
        $this->setProp($plugin, 'enabled', true);
        $this->invoke($plugin, 'syncWatchlistFromAniList');
        $this->assertSame(1, $fresh->viewerCalls, 'the fresh client is asked again, not trusted on the old answer');

        $plugin->onDisable();
        $this->assertFalse($this->prop($plugin, 'viewerVerified'), 'disabling clears the pairing with the client');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function typeFields(mixed $fixture, string $typeName): array
    {
        $this->assertIsArray($fixture);
        $data = $fixture['data'] ?? null;
        if (!is_array($data)) {
            return [];
        }

        $entry = $data[$typeName] ?? null;
        if (!is_array($entry)) {
            return [];
        }

        $fields = $entry['fields'] ?? null;

        return is_array($fields) ? $fields : [];
    }

    /**
     * Boundary read of one introspection node: the fixture is untyped JSON,
     * so every nested map is narrowed through here (fail loud on shape drift).
     *
     * @return array<mixed, mixed>
     */
    private function shape(mixed $node, string $label): array
    {
        if (!is_array($node)) {
            $this->fail($label . ' must be an array, got ' . get_debug_type($node));
        }

        return $node;
    }

    /**
     * @param array<mixed, mixed> $fields
     * @return list<string>
     */
    private function fieldNames(array $fields): array
    {
        $names = [];
        foreach ($fields as $field) {
            if (is_array($field) === true && is_string($field['name'] ?? null) === true) {
                $names[] = $field['name'];
            }
        }

        return $names;
    }

    /**
     * @param array<mixed, mixed> $fields
     * @return array<mixed, mixed>
     */
    private function field(array $fields, string $name): array
    {
        foreach ($fields as $field) {
            if (is_array($field) === true && ($field['name'] ?? null) === $name) {
                return $field;
            }
        }

        return [];
    }

    /**
     * @return array{level: string, message: string, context: array<mixed>}|null
     */
    private function recordWith(UsernameGuardRecordingLogger $logger, string $needle): ?array
    {
        foreach ($logger->records as $record) {
            if (str_contains($record['message'], $needle)) {
                return $record;
            }
        }

        return null;
    }

    private function prop(object $obj, string $name): mixed
    {
        for ($class = new \ReflectionClass($obj); $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty($name)) {
                return $class->getProperty($name)->getValue($obj);
            }
        }

        throw new \RuntimeException("Property {$name} not found on " . $obj::class);
    }

    private function assertCleanProjection(mixed $logged): void
    {
        $this->assertIsString($logged);
        $this->assertDoesNotMatchRegularExpression(
            '/[\x00-\x1F\x7F]/',
            $logged,
            'no control byte (CR/LF/ESC/NUL) may reach a log line'
        );
        $this->assertStringNotContainsString("\u{202E}", $logged, 'bidi override must not reach the log stream');
        $this->assertStringNotContainsString("\u{2066}", $logged, 'bidi isolate must not reach the log stream');
        $this->assertLessThanOrEqual(211, mb_strlen($logged), 'username projection = cap + [truncated] marker');
        $this->assertStringStartsWith('joe', $logged, 'the projection must stay recognizable');
    }

    private function makePlugin(string $username, UsernameGuardRecordingLogger $logger, AniListApi $api): AniListPlugin
    {
        $ref = new \ReflectionClass(new class extends AniListPlugin {
            public function __construct()
            {
                // skip the real constructor: collaborators are seated per test
            }

            protected function budgetSlotPath(): ?string
            {
                return null; // ledger-off venue: pacing is pinned by the fake-clock
            }

            /**
             * phlix-anilist-043: fake-clock venue. This file pins what the
             * walk LOGS (scrub/cap of the username), not its pacing — so the
             * per-page degraded usleep (0.05s x 99 boundaries on a cap-length
             * walk) is pure incidental wall time here. microSleep() is the
             * plugin's designated seam (phlix-anilist-040).
             */
            protected function microSleep(float $seconds): void
            {
                // recorded nowhere; pacing is pinned by AniListProgressPacingTest
            }
        });
        /** @var AniListPlugin $plugin */
        $plugin = $ref->newInstanceWithoutConstructor();

        // Direct construction deliberately skips the fromArray() parse
        // boundary: the log sites must hold on their own.
        $this->setProp($plugin, 'settings', new AniListSettings(accessToken: 'tok', username: $username));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'logger', $logger);
        $this->setProp($plugin, 'itemRepository', new ItemRepository());

        return $plugin;
    }

    /**
     * Walk-side client double. The Law-4 guard dials viewer() before any
     * list page, so the stub answers it: $viewerName is the account the
     * token really owns (null = unauthenticated arm), $viewerThrows the
     * transport-failure arm. Default 'animefan' pairs with makePlugin's
     * conventional username so the Law-2 walk tests keep walking.
     */
    private function listApi(
        bool $fail,
        bool $fullPages = false,
        string|null $viewerName = 'animefan',
        bool $viewerThrows = false,
    ): UsernameGuardListApi {
        return new UsernameGuardListApi($fail, $fullPages, $viewerName, $viewerThrows);
    }

    /**
     * Write-back-side client double for the mirror half of the split-brain
     * law: progress paths must never probe or save on a mismatched pairing.
     */
    private function progressApi(string|null $viewerName = 'animefan'): UsernameGuardProgressApi
    {
        return new UsernameGuardProgressApi($viewerName);
    }

    private function setProp(object $obj, string $name, mixed $value): void
    {
        for ($class = new \ReflectionClass($obj); $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty($name)) {
                $class->getProperty($name)->setValue($obj, $value);

                return;
            }
        }

        throw new \RuntimeException("Property {$name} not found on " . $obj::class);
    }

    private function invoke(object $obj, string $method, mixed ...$args): mixed
    {
        return (new \ReflectionMethod($obj, $method))->invoke($obj, ...$args);
    }
}

/**
 * Minimal PSR-3 recording logger local to this suite (no cross-file
 * dependency on another test file's helper class).
 */
final class UsernameGuardRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_string($level)
                ? $level
                : throw new \InvalidArgumentException('expected a string LogLevel, got ' . get_debug_type($level)),
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * @return array<mixed>
     */
    public function contextFor(string $needle): array
    {
        foreach ($this->records as $record) {
            if (str_contains($record['message'], $needle)) {
                return $record['context'];
            }
        }

        throw new \RuntimeException("no log record containing '{$needle}'");
    }
}

/**
 * Capturing transport double for the Law 3 client-admission tests: records
 * whether ANY request was dispatched and the GraphQL variables of the last
 * one, answering every call with an empty page.
 */
final class UsernameGuardCapturingHttp implements HttpClientInterface
{
    public bool $dispatched = false;

    public string $lastQuery = '';

    /** @var array<string, mixed> */
    public array $lastVariables = [];

    /** @var array<string, mixed> */
    public array $lastHeaders = [];

    public function get(string $url, array $params = [], array $headers = []): array
    {
        $this->dispatched = true;

        return [];
    }

    public function post(string $url, array $data, array $headers = []): array
    {
        $this->dispatched = true;

        /** @var array<array-key, mixed> $variables */
        $variables = is_array($data['variables'] ?? null) === true ? $data['variables'] : [];
        $this->lastVariables = $variables;
        $this->lastQuery = is_string($data['query'] ?? null) === true ? $data['query'] : '';
        $this->lastHeaders = $headers;

        return [];
    }
}

/**
 * Transport double answering every request with one canned decoded body —
 * for the viewer() projection arms (fragment / null / absent / junk) that
 * never involve the plugin-side latch.
 */
final class UsernameGuardRespondingHttp implements HttpClientInterface
{
    /**
     * @param array<array-key, mixed> $response
     */
    public function __construct(private array $response)
    {
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        return $this->response;
    }

    public function post(string $url, array $data, array $headers = []): array
    {
        return $this->response;
    }
}

/**
 * Transport double that hard-refuses any dial: the username-guard suites
 * prove request shapes through the capturing double and behaviour through
 * the responding one; an unexpected third dial must explode, not mutate.
 */
final class UsernameGuardUnusedHttp implements HttpClientInterface
{
    public function post(string $url, array $data, array $headers = []): array
    {
        throw new \LogicException('unused double');
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        throw new \LogicException('unused double');
    }
}

/**
 * Walk-side client double (named so the widened phpstan run sees the
 * counters): the Law-4 guard dials viewer() before any list page, so the
 * stub answers it: $viewerName is the account the token really owns
 * (null = unauthenticated arm), $viewerThrows the transport-failure arm.
 * Default 'animefan' pairs with makePlugin's conventional username so the
 * Law-2 walk tests keep walking.
 */
final class UsernameGuardListApi extends AniListApi
{
    public int $viewerCalls = 0;

    public int $listCalls = 0;

    public function __construct(
        private bool $fail,
        private bool $fullPages,
        private string|null $viewerName,
        private bool $viewerThrows,
    ) {
        parent::__construct(new UsernameGuardUnusedHttp(), 'tok', new NullLogger());
    }

    public function viewer(): ?array
    {
        $this->viewerCalls++;

        if ($this->viewerThrows) {
            throw new AniListApiException('token-account check failed');
        }

        return $this->viewerName === null ? null : ['id' => 7, 'name' => $this->viewerName];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getUserAnimeList(string $username, ?string $status = null, int $page = 1, int $perPage = 50, ?int $updatedAtGe = null): array
    {
        $this->listCalls++;

        if ($this->fail) {
            throw new AniListApiException('list fetch failed');
        }

        // A full page of media-less entries keeps the walk going
        // until the page cap without touching the repository.
        return $this->fullPages ? array_fill(0, $perPage, ['media' => null]) : [];
    }
}

/**
 * Write-back-side client double for the mirror half of the split-brain
 * law: progress paths must never probe or save on a mismatched pairing.
 */
final class UsernameGuardProgressApi extends AniListApi
{
    public int $viewerCalls = 0;

    public int $probeCalls = 0;

    public int $saveCalls = 0;

    public function __construct(private string|null $viewerName)
    {
        parent::__construct(new UsernameGuardUnusedHttp(), 'tok', new NullLogger());
    }

    public function viewer(): ?array
    {
        $this->viewerCalls++;

        return $this->viewerName === null ? null : ['id' => 7, 'name' => $this->viewerName];
    }

    public function getMediaListProgress(int $mediaId): ?int
    {
        $this->probeCalls++;

        return null;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function saveEpisodeProgress(int $mediaId, int $episode, ?int $score = null, ?string $status = null): array
    {
        $this->saveCalls++;

        return ['saved' => true];
    }
}
