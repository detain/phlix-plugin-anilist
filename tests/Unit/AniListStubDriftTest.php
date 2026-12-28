<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;

/**
 * Drift guard for the analysis-only stub tree under tests/Stub/.
 *
 * PHPStan analyses src/ and tests/ against hand-written mirrors of the two
 * host-supplied Workerman classes (never present in this plugin's vendor)
 * and against static mirrors of the two runtime test doubles defined in
 * tests/bootstrap.php. An earlier revision of the Timer mirror carried a
 * fabricated remove() that the vendor class does not have; the plugin's
 * onDisable() called it inside a blanket catch, so disable silently armed
 * nothing while the analyzer stayed green (phlix-anilist-002). Widening
 * static analysis to the tests/Stub tree (phlix-anilist-045) only closes
 * that class of bug if the mirrors themselves are policed: this test pins
 * the exact member surface of every stub against its provenance, so a
 * fabricated, renamed or dropped member reddens the suite instead of
 * quietly re-widening the analyzer's blind spot.
 *
 * Provenance for each pinned surface is recorded at the assertion site.
 */
final class AniListStubDriftTest extends TestCase
{
    /**
     * Vendor workerman/workerman src/Timer.php exposes the static surface
     * init(), repeat(), delay(), signalHandle(), add(), sleep(), del(),
     * delAll() — there is NO remove(). This plugin only calls add(), del()
     * and sleep() (grep 'Timer::' src/), so the mirror must expose exactly
     * that used subset and never the fabricated name.
     */
    public function test_timerStubExposesOnlyTheVendorMethodsThisPluginCalls(): void
    {
        $surface = self::stubSurface(__DIR__ . '/../Stub/WorkermanTimer.php');

        self::assertSame(['add', 'del', 'sleep'], array_keys($surface['methods']));
        self::assertNotContains(
            'remove',
            array_keys($surface['methods']),
            'Workerman\Timer has no remove() in the vendor; a mirror that grows one is the phlix-anilist-002 fabrication returning',
        );
        self::assertSame([], $surface['properties']);
    }

    /**
     * Vendor workerman/http-client v3.1.3 src/Client.php: this plugin dials
     * through the constructor and request() only (src/HttpClient.php:476),
     * so the mirror must expose exactly those two methods. It additionally
     * keeps the constructor options as a promoted property (documented
     * stub-side convenience mirroring the options the vendor stores).
     */
    public function test_httpClientStubExposesOnlyTheVendorMethodsThisPluginCalls(): void
    {
        $surface = self::stubSurface(__DIR__ . '/../Stub/WorkermanHttpClient.php');

        self::assertSame(['__construct', 'request'], array_keys($surface['methods']));
        self::assertSame(['options:array'], $surface['properties']);
    }

    /**
     * The MediaItem mirror must equal the runtime double it stands in for:
     * tests/bootstrap.php defines MediaItemStubForAniList and class-aliases
     * it onto Phlix\Media\Library\MediaItem. The readonly modifier is not
     * compared — the mirror declares promoted readonly props while the
     * runtime spy keeps them writable so tests can seat rows; member names
     * and native types must match exactly in both directions.
     */
    public function test_mediaItemMirrorMatchesTheRuntimeStubSurface(): void
    {
        self::assertStubMatchesRuntime(__DIR__ . '/../Stub/MediaItem.php', 'MediaItemStubForAniList');
    }

    /**
     * The ItemRepository mirror must equal the runtime spy from
     * tests/bootstrap.php (host-contract methods plus the recording props
     * the widened analyzer resolves $repo->rows[...] chains through). A new
     * spy prop on either side without the other is surface drift.
     */
    public function test_itemRepositoryMirrorMatchesTheRuntimeSpySurface(): void
    {
        self::assertStubMatchesRuntime(__DIR__ . '/../Stub/ItemRepository.php', 'ItemRepositoryStub');
    }

    /**
     * The plugin composer tree must never vendor workerman: the analysis stubs
     * in tests/Stub/ stand in for a host-only runtime, and a real package in
     * vendor/ could shadow their surface unnoticed (phlix-anilist-002/045).
     * The probe reads the composer manifest instead of asking class_exists:
     * several pre-existing transport tests deliberately class_alias fakes onto
     * the Workerman names for their own legs, so runtime resolution proves
     * nothing either way across a full suite run.
     */
    public function test_workermanRuntimeIsAbsentFromThePluginVendorTree(): void
    {
        $installedPath = \dirname(__DIR__, 2) . '/vendor/composer/installed.json';
        self::assertTrue(is_readable($installedPath), 'composer must report its installed packages');

        $installed = json_decode((string) file_get_contents($installedPath), true);
        $packages = [];
        if (is_array($installed)) {
            $packages = isset($installed['packages']) && is_array($installed['packages'])
                ? $installed['packages']
                : (array_is_list($installed) ? $installed : []);
        }

        $names = [];
        foreach ($packages as $package) {
            if (is_array($package)) {
                $name = $package['name'] ?? null;
                if (is_string($name)) {
                    $names[] = $name;
                }
            }
        }

        $vendored = array_values(array_filter(
            $names,
            static fn (string $name): bool => str_starts_with($name, 'workerman/')
        ));

        self::assertSame(
            [],
            $vendored,
            'workerman reached the plugin vendor tree — reconcile tests/Stub/ against the real classes'
        );
    }

    /**
     * Compare a static mirror file's member surface against a runtime class
     * loaded by tests/bootstrap.php: method names with native parameter
     * types and return type, plus public property names with types.
     */
    private static function assertStubMatchesRuntime(string $file, string $runtimeClass): void
    {
        $stub = self::stubSurface($file);

        self::assertTrue(
            class_exists($runtimeClass, true),
            $runtimeClass . ' must be defined by tests/bootstrap.php for the mirror to have a runtime twin',
        );

        $reflection = new ReflectionClass($runtimeClass);

        $runtimeMethods = [];
        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $declaringClass = $method->getDeclaringClass()->getName();
            $params = array_map(
                static fn (ReflectionParameter $parameter): string => $parameter->getName()
                    . ':' . self::runtimeTypeName($parameter->getType(), $declaringClass),
                $method->getParameters(),
            );

            $runtimeMethods[$method->getName()] = [
                'params' => $params,
                'return' => self::runtimeTypeName($method->getReturnType(), $declaringClass),
            ];
        }

        ksort($runtimeMethods);

        $runtimeProperties = [];
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $runtimeProperties[] = $property->getName()
                . ':' . self::runtimeTypeName($property->getType(), $property->getDeclaringClass()->getName());
        }

        sort($runtimeProperties);

        self::assertSame(
            $runtimeMethods,
            $stub['methods'],
            'the mirror ' . basename($file) . ' and runtime ' . $runtimeClass . ' have drifted apart (methods)',
        );
        self::assertSame(
            $runtimeProperties,
            $stub['properties'],
            'the mirror ' . basename($file) . ' and runtime ' . $runtimeClass . ' have drifted apart (public properties)',
        );
    }

    /**
     * Parse an analysis-stub file's public member surface into the same
     * shape built from runtime reflection. The four stub files are ours
     * with a predictable formatting style, so the declaration-level
     * patterns below are the stable contract to scan against.
     *
     * @return array{methods: array<string, array{params: list<string>, return: string}>, properties: list<string>}
     */
    private static function stubSurface(string $file): array
    {
        self::assertFileExists($file);
        $code = file_get_contents($file);
        if (!is_string($code)) {
            self::fail('unable to read the analysis stub ' . $file);
        }

        $methods = [];
        $declared = preg_match_all(
            '/public (?:final )?(?:static )?function (\w+)\s*\(((?:[^()]|\([^()]*\))*)\)\s*(?::\s*(\??[\w\\\\]+))?/',
            $code,
            $declarations,
            PREG_SET_ORDER,
        );
        if ($declared === false || $declared === 0) {
            self::fail('no public methods parsed in ' . $file);
        }

        $properties = [];
        foreach ($declarations as $declaration) {
            $params = [];
            foreach (self::splitParameters($declaration[2]) as $parameter) {
                $parsed = self::parseParameter($parameter);
                if ($parsed !== null) {
                    $params[] = $parsed;
                }
            }

            $methods[$declaration[1]] = [
                'params' => $params,
                'return' => $declaration[3] ?? '',
            ];
        }

        $propertyMatches = [];
        if (
            preg_match_all(
                '/public (?:static )?(?:readonly )?(\??[\w\\\\]+) \$(\w+)/',
                $code,
                $propertyMatches,
                PREG_SET_ORDER,
            ) === false
        ) {
            self::fail('property scan failed for ' . $file);
        }

        foreach ($propertyMatches as $propertyMatch) {
            $properties[] = $propertyMatch[2] . ':' . $propertyMatch[1];
        }

        ksort($methods);
        sort($properties);

        return ['methods' => $methods, 'properties' => $properties];
    }

    /**
     * Split a constructor/method parameter list on top-level commas. The
     * stub files carry no commas inside defaults, so the split is stable.
     *
     * @return list<string>
     */
    private static function splitParameters(string $parameterList): array
    {
        $parameterList = trim($parameterList);

        return $parameterList === '' ? [] : array_map('trim', explode(',', $parameterList));
    }

    /**
     * Normalize one parameter declaration to 'name:type' (native type only;
     * visibility/readonly modifiers, defaults and variadic or by-reference
     * markers are stripped). Untyped parameters normalize to 'name:' so a
     * type added on only one side of the mirror is visible drift.
     */
    private static function parseParameter(string $parameter): ?string
    {
        $segment = trim((string) preg_replace('/\s*=.*$/', '', $parameter));
        $segment = (string) preg_replace('/\b(?:public|private|protected|readonly|final)\b\s+/', '', $segment);

        if (!preg_match('/\$(\w+)$/', $segment, $name)) {
            return null;
        }

        if (preg_match('/^(\??[\w\\\\]+)\s+\$\w+$/', $segment, $typed) === 1) {
            return $name[1] . ':' . $typed[1];
        }

        return $name[1] . ':';
    }

    /**
     * Native type name as runtime reflection reports it, nullable-wrapped.
     *
     * PHP 8.5 changed ReflectionNamedType::getName() for a declared `self`
     * type: it now reports the declaring class name where 8.3 and 8.4 report
     * the literal 'self' (`static` and `parent` are unaffected). The mirror
     * files are parsed from source and carry the literal declaration, so a
     * type naming the declaring class is normalized back to 'self' — the
     * same shape on every supported runtime.
     */
    private static function runtimeTypeName(?ReflectionType $type, string $declaringClass = ''): string
    {
        if ($type === null) {
            return '';
        }

        if (!$type instanceof ReflectionNamedType) {
            // Union types never appear on the stub surface under test.
            return '__unsupported-type__';
        }

        $name = ltrim($type->getName(), '\\');

        if ($declaringClass !== '' && strcasecmp($name, ltrim($declaringClass, '\\')) === 0) {
            return 'self';
        }

        if ($name === 'self' || $name === 'static' || $name === 'parent') {
            return $name;
        }

        return ($type->allowsNull() && $name !== 'mixed' ? '?' : '') . $name;
    }
}
