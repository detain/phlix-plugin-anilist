<?php

/**
 * The generalized SDL anchor harness
 * (phlix-plugin-anilist::S-anilist-032, finding anilist-020).
 *
 * Why this file exists: the repo already had an external anchor — the
 * ToggleFavourite mutation is verified against a recorded upstream
 * introspection fragment under tests/Fixtures/ rather than against the
 * plugin's own strings — but that machinery lived as private helpers inside
 * AniListApiTest and its grammar covered exactly one mutation: named
 * `mutation Op($v: T) { Field(a: $v) { field-only selection } }`. Every
 * QUERY projection (MEDIA_FIELDS, the search shapes, the walk list
 * selection) stayed pinned only to the strings the code itself sends —
 * self-fulfilling pins that survive any upstream rename. anilist-020 named
 * the walk's `updated_at_ge` delta filter as the live example of exactly
 * that disease.
 *
 * What this generalizes:
 * - the operation grammar now covers `query` as well as `mutation`, and
 *   fields carrying inline arguments at EVERY selection level (the shapes
 *   AniListApi emits: `media(search: $search, type: ANIME)`,
 *   `description(asHtml: false)`, `sort: [MEDIA_ID]`, `updated_at_ge:
 *   $updatedAt`), including list literals and enum/boolean/number literals;
 * - argument NAMES are checked against the recorded upstream arg lists at
 *   every level, and `$variable` declarations are checked against the
 *   recorded argument types (Int→Float input coercion accepted, everything
 *   else must match by named type);
 * - enum literals must be members of the recorded enum; boolean/number/
 *   string literals must sit at a matching scalar;
 * - selections descend the recorded type graph exactly as the mutation
 *   anchor did: a field the record does not define reddens the anchor.
 *
 * The grammar accepted is exactly the shape AniListApi emits; any other
 * text fails loudly instead of checking nothing — the same law the
 * ToggleFavourite anchor was born with. Declared-but-unused variables are
 * tolerated: upstream accepts them (the no-status walk arm rides one today),
 * so the anchor checks what the SCHEMA says, not what hygiene prefers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList\Support;

use PHPUnit\Framework\Assert;

final class AniListSchemaAnchor
{
    /** @var array<string, array<array-key, mixed>> recorded type name => type record */
    private array $types;

    /** @param array<string, array<array-key, mixed>> $types */
    private function __construct(array $types)
    {
        $this->types = $types;
    }

    /**
     * Load a recorded introspection fragment (the verbatim response body of
     * the __type query documented in the fixture's sibling .meta.json).
     */
    public static function fromFixture(string $path): self
    {
        Assert::assertFileExists($path);

        /** @var array<array-key, mixed> $fixture */
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        /** @var mixed $data */
        $data = $fixture['data'] ?? null;
        Assert::assertIsArray($data, 'the recorded anchor must carry a data envelope');

        /** @var array<string, array<array-key, mixed>> $data */
        return new self($data);
    }

    /**
     * Anchor one dispatched operation: parse the document, then check the
     * root field, every argument (name, type, literal) and every selected
     * field against the recorded upstream types.
     *
     * @param array<mixed, mixed> $dispatchedVariables the variables map sent with the document
     */
    public function anchor(string $document, array $dispatchedVariables, string $context): void
    {
        $operation = self::parseOperation($document, $context);

        // An undeclared dispatched variable is a GraphQL validation error
        // upstream — the wire can only carry what the document declares.
        foreach (array_keys($dispatchedVariables) as $name) {
            Assert::assertIsString($name);
            Assert::assertArrayHasKey(
                $name,
                $operation['variables'],
                sprintf('%s dispatches $%s, which the emitted document never declares', $context, $name)
            );
        }

        $rootType = $operation['kind'] === 'mutation' ? 'Mutation' : 'Query';
        $rootFields = $this->recordedFields($rootType, $context);
        Assert::assertArrayHasKey(
            $operation['rootField'],
            $rootFields,
            sprintf(
                '%s rides root field %s.%s, which the recorded upstream schema does not define',
                $context,
                $rootType,
                $operation['rootField']
            )
        );

        /** @var array<array-key, mixed> $rootRecord */
        $rootRecord = $rootFields[$operation['rootField']];
        $this->checkArguments(
            $context,
            $rootType . '.' . $operation['rootField'],
            $rootRecord,
            $operation['rootArgs'],
            $operation['variables']
        );

        /** @var mixed $rootTypeRef */
        $rootTypeRef = $rootRecord['type'] ?? null;
        $returnType = self::namedType(is_array($rootTypeRef) === true ? $rootTypeRef : []);
        Assert::assertNotNull(
            $returnType,
            sprintf('%s: the recorded %s.%s carries no resolvable return type', $context, $rootType, $operation['rootField'])
        );

        $this->checkSelection($context, $returnType, $operation['selection'], $operation['variables']);
    }

    /**
     * Does the record define <fieldName> on <typeName>? Public so a test can
     * pin the MEDIA_FIELDS roster member-by-member against upstream reality,
     * not just through one emitted wire.
     */
    public function hasField(string $typeName, string $fieldName): bool
    {
        $fields = $this->recordedFields($typeName, 'probe');

        return isset($fields[$fieldName]) === true;
    }

    /**
     * Is <argName> among the upstream arguments recorded for <type>.<field>?
     * Public so a test can pin the ABSENCE of a filter the walk reaches for
     * (the updated_at_ge conviction) against the record, not against prose.
     */
    public function hasFieldArgument(string $typeName, string $fieldName, string $argName): bool
    {
        $fields = $this->recordedFields($typeName, 'probe');
        if (isset($fields[$fieldName]) === false) {
            return false;
        }

        /** @var array<array-key, mixed> $record */
        $record = $fields[$fieldName];
        /** @var mixed $args */
        $args = $record['args'] ?? null;
        if (is_array($args) === false) {
            return false;
        }

        foreach ($args as $arg) {
            if (is_array($arg) === true && ($arg['name'] ?? null) === $argName) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array{args: list<array{0: string, 1: array<array-key, mixed>}>, sel: array<string, mixed>|null}> $tree
     * @param array<string, string> $declared
     */
    private function checkSelection(string $context, string $typeName, array $tree, array $declared): void
    {
        $fields = $this->recordedFields($typeName, $context);

        foreach ($tree as $field => $node) {
            Assert::assertArrayHasKey(
                $field,
                $fields,
                sprintf(
                    '%s selects %s.%s, which the recorded upstream schema does not define',
                    $context,
                    $typeName,
                    (string) $field
                )
            );

            /** @var array<array-key, mixed> $record */
            $record = $fields[$field];
            /** @var mixed $node */
            Assert::assertIsArray($node, sprintf('%s: malformed selection node under %s.%s', $context, $typeName, (string) $field));
            /** @var array{args: list<array{0: string, 1: array<array-key, mixed>}>, sel: array<string, mixed>|null} $node */

            $this->checkArguments($context, $typeName . '.' . (string) $field, $record, $node['args'], $declared);

            if ($node['sel'] === null) {
                continue;
            }

            /** @var mixed $fieldType */
            $fieldType = $record['type'] ?? null;
            $child = self::namedType(is_array($fieldType) === true ? $fieldType : []);
            Assert::assertNotNull(
                $child,
                sprintf('%s.%s is not a recorded object/list field — the anchor cannot descend it', $typeName, (string) $field)
            );
            /** @var array<string, mixed> $sel */
            $sel = $node['sel'];
            $this->checkSelection($context, $child, $sel, $declared);
        }
    }

    /**
     * @param array<array-key, mixed> $fieldRecord the recorded field (may lack args detail)
     * @param list<array{0: string, 1: array<array-key, mixed>}> $arguments
     * @param array<string, string>   $declared
     */
    private function checkArguments(string $context, string $fieldPath, array $fieldRecord, array $arguments, array $declared): void
    {
        if ($arguments === []) {
            return;
        }

        /** @var mixed $recorded */
        $recorded = $fieldRecord['args'] ?? null;
        Assert::assertIsArray(
            $recorded,
            sprintf('%s: %s is recorded without argument detail — the anchor cannot certify arguments passed to it', $context, $fieldPath)
        );

        $byName = [];
        foreach ($recorded as $arg) {
            if (is_array($arg) === true && is_string($arg['name'] ?? null) === true) {
                /** @var array<array-key, mixed> $arg */
                $byName[$arg['name']] = $arg;
            }
        }

        foreach ($arguments as $pair) {
            /** @var array{0: string, 1: array<array-key, mixed>} $pair */
            $name = $pair[0];
            Assert::assertArrayHasKey(
                $name,
                $byName,
                sprintf(
                    '%s: %s(%s:) is not an upstream argument (recorded args: %s)',
                    $context,
                    $fieldPath,
                    $name,
                    implode(', ', array_keys($byName))
                )
            );

            /** @var array<array-key, mixed> $argRecord */
            $argRecord = $byName[$name];
            /** @var mixed $argType */
            $argType = $argRecord['type'] ?? null;
            $this->checkValue($context, $fieldPath . '(' . $name . ':)', is_array($argType) === true ? $argType : [], $pair[1], $declared);
        }
    }

    /**
     * @param array<array-key, mixed> $typeRef recorded type reference for the argument position
     * @param array<array-key, mixed> $value parsed literal or variable
     * @param array<string, string>   $declared
     */
    private function checkValue(string $context, string $position, array $typeRef, array $value, array $declared): void
    {
        /** @var array{0: string, 1: mixed} $pair */
        $pair = $value;
        $form = $pair[0];
        $payload = $pair[1];

        if ($form === 'list') {
            Assert::assertSame(
                'LIST',
                $typeRef['kind'] ?? null,
                sprintf('%s: a list literal sits at %s, which upstream does not type as a list', $context, $position)
            );
            /** @var mixed $ofType */
            $ofType = $typeRef['ofType'] ?? null;
            $elementRef = is_array($ofType) === true ? $ofType : [];

            /** @var list<array<array-key, mixed>> $payload */
            foreach ($payload as $member) {
                $this->checkValue($context, $position . '[]', $elementRef, $member, $declared);
            }

            return;
        }

        /** @var mixed $payload */
        $named = self::namedType($typeRef);
        Assert::assertNotNull(
            $named,
            sprintf('%s: %s rides an unresolvable recorded type — the anchor checks only what it can resolve', $context, $position)
        );

        if ($form === 'var') {
            /** @var string $payload */
            Assert::assertArrayHasKey(
                $payload,
                $declared,
                sprintf('%s references $%s, which the document does not declare', $context, $payload)
            );
            $declaredNamed = self::namedTypeString($declared[$payload]);

            // GraphQL input coercion widens Int to Float; nothing else drifts.
            $coerced = $declaredNamed === 'Int' && $named === 'Float';
            Assert::assertTrue(
                $declaredNamed === $named || $coerced,
                sprintf(
                    '%s: $%s is declared %s but upstream %s takes %s',
                    $context,
                    $payload,
                    $declared[$payload],
                    $position,
                    self::typeString($typeRef)
                )
            );

            return;
        }

        /** @var string $payload */
        if ($form === 'bool') {
            Assert::assertSame(
                'Boolean',
                $named,
                sprintf('%s: literal %s sits at non-Boolean position %s', $context, $payload, $position)
            );

            return;
        }

        if ($form === 'number') {
            Assert::assertTrue(
                $named === 'Int' || $named === 'Float',
                sprintf('%s: literal %s sits at non-numeric position %s', $context, $payload, $position)
            );
            if (strpos($payload, '.') !== false) {
                Assert::assertSame('Float', $named, sprintf('%s: float literal %s at Int position %s', $context, $payload, $position));
            }

            return;
        }

        if ($form === 'string') {
            Assert::assertTrue(
                $named === 'String' || $named === 'ID',
                sprintf('%s: string literal %s sits at non-string position %s', $context, $payload, $position)
            );

            return;
        }

        // Enum literal: must be a member of a recorded enum.
        Assert::assertArrayHasKey(
            $named,
            $this->types,
            sprintf('%s: cannot certify literal %s against unrecorded type %s', $context, $payload, $named)
        );
        /** @var array<array-key, mixed> $enumType */
        $enumType = $this->types[$named];
        Assert::assertSame(
            'ENUM',
            $enumType['kind'] ?? null,
            sprintf('%s: literal %s sits at %s, which the record does not type as an enum', $context, $payload, $named)
        );
        /** @var mixed $values */
        $values = $enumType['enumValues'] ?? null;
        Assert::assertIsArray($values, sprintf('%s: recorded enum %s carries no value list', $context, $named));
        $members = [];
        foreach ($values as $v) {
            if (is_array($v) === true && is_string($v['name'] ?? null) === true) {
                $members[] = $v['name'];
            }
        }
        Assert::assertContains(
            $payload,
            $members,
            sprintf('%s: %s is not a member of upstream enum %s (recorded: %s)', $context, $position, $named, implode(', ', $members))
        );
    }

    /**
     * @return array<string, array<array-key, mixed>>
     */
    private function recordedFields(string $typeName, string $context): array
    {
        Assert::assertArrayHasKey($typeName, $this->types, 'the anchor records no type ' . $typeName);

        /** @var array<array-key, mixed> $type */
        $type = $this->types[$typeName];
        /** @var mixed $fields */
        $fields = $type['fields'] ?? null;
        Assert::assertIsArray($fields, 'recorded type ' . $typeName . ' carries no field list');

        $byName = [];
        foreach ($fields as $field) {
            Assert::assertIsArray($field);
            /** @var mixed $name */
            $name = $field['name'] ?? null;
            Assert::assertIsString($name);
            $byName[$name] = $field;
        }

        return $byName;
    }

    /**
     * Parse the emitted operation: `query|mutation Name($v: T, ...) { Root(a:
     * v, ...) { field(args) { ... } ... } }`. The grammar is exactly what
     * AniListApi emits; anything else fails loudly.
     *
     * @return array{kind: string, variables: array<string, string>, rootField: string,
     *     rootArgs: list<array{0: string, 1: array<array-key, mixed>}>,
     *     selection: array<string, array{args: list<array{0: string, 1: array<array-key, mixed>}>, sel: array<string, mixed>|null}>}
     */
    private static function parseOperation(string $document, string $context): array
    {
        $tokens = self::lex($document, $context);
        $pos = 0;

        $kind = 'query';
        if (($tokens[$pos]['type'] ?? '') === 'name' && ($tokens[$pos]['text'] ?? '') === 'mutation') {
            $kind = 'mutation';
            $pos++;
        } elseif (($tokens[$pos]['type'] ?? '') === 'name' && ($tokens[$pos]['text'] ?? '') === 'query') {
            $pos++;
        }

        // Optional operation name.
        if (($tokens[$pos]['type'] ?? '') === 'name') {
            $pos++;
        }

        $variables = [];
        if (($tokens[$pos]['type'] ?? '') === 'oparen') {
            $pos++;
            while (($tokens[$pos]['type'] ?? '') === 'var') {
                $name = substr((string) $tokens[$pos]['text'], 1);
                $pos++;
                Assert::assertSame('colon', (string) ($tokens[$pos]['type'] ?? ''), $context . ': expected : after $' . $name);
                $pos++;
                $variables[$name] = self::parseTypeRef($tokens, $pos, $context);
            }
            Assert::assertSame('cparen', (string) ($tokens[$pos]['type'] ?? ''), $context . ': malformed variable declaration list');
            $pos++;
        }

        Assert::assertSame('open', (string) ($tokens[$pos]['type'] ?? ''), $context . ': the operation body never opened');
        $pos++;

        Assert::assertSame('name', (string) ($tokens[$pos]['type'] ?? ''), $context . ': the operation must carry exactly one root field');
        $rootField = (string) $tokens[$pos]['text'];
        $pos++;

        $rootArgs = [];
        if (($tokens[$pos]['type'] ?? '') === 'oparen') {
            [$rootArgs, $pos] = self::parseArguments($tokens, $pos, $context);
        }

        Assert::assertSame('open', (string) ($tokens[$pos]['type'] ?? ''), $context . ': the root field must open a selection set');
        $pos++;
        [$selection, $pos] = self::parseSelectionBody($tokens, $pos, $context);

        // One root field only: the emitted documents are single-root.
        Assert::assertSame('close', (string) ($tokens[$pos]['type'] ?? ''), $context . ': the operation carries more than one root field');
        $pos++;
        Assert::assertSame($pos, count($tokens), $context . ': trailing text after the operation');

        return [
            'kind' => $kind,
            'variables' => $variables,
            'rootField' => $rootField,
            'rootArgs' => $rootArgs,
            'selection' => $selection,
        ];
    }

    /**
     * @param list<array{type: string, text: string}> $tokens
     *
     * @return array{0: array<string, array{args: list<array{0: string, 1: array<array-key, mixed>}>, sel: array<string, mixed>|null}>, 1: int}
     */
    private static function parseSelectionBody(array $tokens, int $pos, string $context): array
    {
        $tree = [];

        while (true) {
            $token = $tokens[$pos] ?? null;
            if ($token === null) {
                Assert::fail($context . ': the selection never closed');
            }

            if ($token['type'] === 'close') {
                $pos++;

                return [$tree, $pos];
            }

            Assert::assertSame('name', $token['type'], $context . ': token ' . $token['text'] . ' is not a plain field name — the anchor checks only what it can resolve');
            $field = $token['text'];
            $pos++;

            $args = [];
            if (($tokens[$pos]['type'] ?? '') === 'oparen') {
                [$args, $pos] = self::parseArguments($tokens, $pos, $context);
            }

            $sel = null;
            if (($tokens[$pos]['type'] ?? '') === 'open') {
                $pos++;
                [$sel, $pos] = self::parseSelectionBody($tokens, $pos, $context);
            }

            $tree[$field] = ['args' => $args, 'sel' => $sel];
        }
    }

    /**
     * @param list<array{type: string, text: string}> $tokens
     *
     * @return array{0: list<array{0: string, 1: array<array-key, mixed>}>, 1: int}
     */
    private static function parseArguments(array $tokens, int $pos, string $context): array
    {
        $pos++; // consume (
        $args = [];

        while (true) {
            $token = $tokens[$pos] ?? null;
            if ($token === null) {
                Assert::fail($context . ': an argument list never closed');
            }

            if ($token['type'] === 'cparen') {
                $pos++;

                return [$args, $pos];
            }

            Assert::assertSame('name', $token['type'], $context . ': argument name outside the anchor grammar: ' . $token['text']);
            $name = $token['text'];
            $pos++;

            Assert::assertSame('colon', (string) ($tokens[$pos]['type'] ?? ''), $context . ': expected : after argument name ' . $name);
            $pos++;

            [$value, $pos] = self::parseValue($tokens, $pos, $context);
            $args[] = [$name, $value];
        }
    }

    /**
     * @param list<array{type: string, text: string}> $tokens
     *
     * @return array{0: array<array-key, mixed>, 1: int}
     */
    private static function parseValue(array $tokens, int $pos, string $context): array
    {
        $token = $tokens[$pos] ?? null;
        if ($token === null) {
            Assert::fail($context . ': an argument value is missing');
        }

        if ($token['type'] === 'openbracket') {
            $pos++;
            $members = [];
            while (true) {
                $t = $tokens[$pos] ?? null;
                if ($t === null) {
                    Assert::fail($context . ': a list literal never closed');
                }
                if ($t['type'] === 'closebracket') {
                    $pos++;

                    return [['list', $members], $pos];
                }
                [$member, $pos] = self::parseValue($tokens, $pos, $context);
                $members[] = $member;
            }
        }

        $pos++;
        if ($token['type'] === 'var') {
            return [['var', substr($token['text'], 1)], $pos];
        }

        if ($token['type'] === 'string') {
            return [['string', $token['text']], $pos];
        }

        if ($token['type'] === 'number') {
            return [['number', $token['text']], $pos];
        }

        Assert::assertSame('name', $token['type'], $context . ': argument value outside the anchor grammar: ' . $token['text']);

        if ($token['text'] === 'true' || $token['text'] === 'false') {
            return [['bool', $token['text']], $pos];
        }

        return [['enum', $token['text']], $pos];
    }

    /**
     * @param list<array{type: string, text: string}> $tokens
     */
    private static function parseTypeRef(array $tokens, int &$pos, string $context): string
    {
        $text = '';
        $isList = false;
        if (($tokens[$pos]['type'] ?? '') === 'openbracket') {
            $text = '[';
            $isList = true;
            $pos++;
        }

        Assert::assertSame('name', (string) ($tokens[$pos]['type'] ?? ''), $context . ': variable type outside the anchor grammar');
        $text .= $tokens[$pos]['text'];
        $pos++;

        if (($tokens[$pos]['type'] ?? '') === 'bang') {
            $text .= '!';
            $pos++;
        }

        if ($isList === true) {
            Assert::assertSame('closebracket', (string) ($tokens[$pos]['type'] ?? ''), $context . ': unterminated list type');
            $text .= ']';
            $pos++;
            if (($tokens[$pos]['type'] ?? '') === 'bang') {
                $text .= '!';
                $pos++;
            }
        }

        return $text;
    }

    /**
     * Tokenise the document. Whitespace and commas are insignificant; every
     * other byte must land inside a recognized token or the parse fails
     * loudly — the anchor only certifies what it can read.
     *
     * @return list<array{type: string, text: string}>
     */
    private static function lex(string $source, string $context): array
    {
        $pattern =
            '/(?<open>\\{)|(?<close>\\})|(?<oparen>\\()|(?<cparen>\\))|(?<openbracket>\\[)|(?<closebracket>\\])'
            . '|(?<colon>:)|(?<bang>!)|(?<var>\\$[A-Za-z_][A-Za-z0-9_]*)'
            . '|(?<string>"(?:[^"\\\\]|\\\\.)*")|(?<number>-?[0-9]+(?:\\.[0-9]+)?)'
            . '|(?<name>[A-Za-z_][A-Za-z0-9_]*)/';

        $matched = preg_match_all($pattern, $source, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        Assert::assertIsInt($matched);

        $tokens = [];
        $consumed = 0;
        foreach ($found as $set) {
            /** @var array<string|int, array{0: string|null, 1: int}|null> $set */
            $gap = substr($source, $consumed, (int) $set[0][1] - $consumed);
            Assert::assertSame(
                1,
                preg_match('/\\A[\\s,]*\\z/', $gap),
                $context . ': text outside the anchor grammar: ' . var_export($gap, true)
            );

            // UNMATCHED_AS_NULL + OFFSET_CAPTURE reports an unmatched group
            // as [null, -1], so the guard must demand a non-empty STRING
            // payload — not merely a non-null entry.
            $type = '';
            $text = '';
            foreach ($set as $key => $part) {
                if (is_string($key) === true && is_array($part) === true && is_string($part[0]) === true && $part[0] !== '') {
                    $type = $key;
                    $text = $part[0];

                    break;
                }
            }
            Assert::assertNotSame('', $type, $context . ': matched an empty token');
            $tokens[] = ['type' => $type, 'text' => $text];
            $consumed = (int) $set[0][1] + strlen((string) $set[0][0]);
        }

        $tail = substr($source, $consumed);
        Assert::assertSame(1, preg_match('/\\A[\\s,]*\\z/', $tail), $context . ': trailing text outside the anchor grammar: ' . var_export($tail, true));

        return $tokens;
    }

    /**
     * Unwrap LIST/NON_NULL wrappers down to the underlying named type.
     *
     * @param array<array-key, mixed> $typeRef
     */
    private static function namedType(array $typeRef): ?string
    {
        $ref = $typeRef;
        while (true) {
            /** @var mixed $name */
            $name = $ref['name'] ?? null;
            if (is_string($name) === true) {
                return $name;
            }
            /** @var mixed $next */
            $next = $ref['ofType'] ?? null;
            if (is_array($next) === false) {
                return null;
            }
            /** @var array<array-key, mixed> $ref */
            $ref = $next;
        }
    }

    /**
     * @param array<array-key, mixed> $typeRef
     */
    private static function typeString(array $typeRef): string
    {
        /** @var mixed $name */
        $name = $typeRef['name'] ?? null;
        if (is_string($name) === true) {
            return $name;
        }
        /** @var mixed $kind */
        $kind = $typeRef['kind'] ?? null;
        /** @var mixed $ofType */
        $ofType = $typeRef['ofType'] ?? null;
        if ($kind === 'LIST' && is_array($ofType) === true) {
            /** @var array<array-key, mixed> $ofType */
            return '[' . self::typeString($ofType) . ']';
        }
        if ($kind === 'NON_NULL' && is_array($ofType) === true) {
            /** @var array<array-key, mixed> $ofType */
            return self::typeString($ofType) . '!';
        }

        return '?';
    }

    /**
     * The named type inside a declaration string like `[Int]`, `Int!`,
     * `MediaListStatus`.
     */
    private static function namedTypeString(string $declared): string
    {
        return trim(str_replace(['[', ']', '!'], '', $declared));
    }
}
