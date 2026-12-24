<?php

/**
 * One-shot local transport stand-in for the executed real-cURL legs
 * (phlix-plugin-anilist::S-anilist-031, finding anilist-019).
 *
 * The point of this file is that NOTHING here mocks cURL: it is a real
 * stream-socket server on 127.0.0.1 that a real libcurl handle dials, so the
 * option matrix, the WRITEFUNCTION sink and the HEADERFUNCTION sink in
 * HttpClient::sendOnceCurl() execute for the first time in CI. The stand-in
 * answers with hand-written HTTP/1.1 bytes (no framework), which is exactly
 * the surface those two callbacks normalize.
 *
 * Usage:
 *   php AniListLocalTransportServer.php <scheme> <pem|-> <mode> <requests> <captureFile>
 *
 *   scheme      'tls' (ssl:// listener, for the TLS-posture arms) or
 *               'plain' (tcp:// listener, for the arms the test relaxes the
 *               HTTPS-only protocol pin to reach)
 *   pem         server certificate PEM for 'tls'; '-' for 'plain'
 *   mode        ok | multi | headers | redirect-302 | oversize | garbage
 *
 * The parent never feeds a byte it did not read from this stand-in, and this
 * stand-in never dials anywhere: the only host it binds is 127.0.0.1, and the
 * only target the tests point cURL at is the port printed here.
 *   requests    connections to serve before exiting
 *   captureFile path the raw request blocks are appended to
 *
 * Protocol with the parent: stdout line 1 is `PORT <n>`, and every served
 * request prints `DONE <n>` — the parent waits for the DONE lines it expects
 * before reading captureFile, so a capture is never read mid-write.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

/*
 * PHPStan level 9 on the CI matrix models the magic global $argv as "might not
 * be defined" (register_argc_argv is SAPI-dependent); $_SERVER['argv'] is the
 * same data through an explicit, narrowed seam — the shape the OMDb sibling's
 * fixture server already carries (S-omdb-012 cure).
 */
$cliArgv = $_SERVER['argv'] ?? [];
if (!is_array($cliArgv) || count($cliArgv) < 6) {
    fwrite(STDERR, "usage: AniListLocalTransportServer.php <scheme> <pem|-> <mode> <requests> <captureFile>\n");
    exit(1);
}

/**
 * One argv slot as a string. Narrowed rather than cast: level 9 treats a
 * `(string)` cast on a mixed offset as an unproven conversion, and the
 * argument vector is exactly that (array<int, mixed>).
 *
 * @param array<int, mixed> $argv
 */
function argv_string(array $argv, int $index): string
{
    $value = $argv[$index] ?? null;

    return is_string($value) === true ? $value : '';
}

/**
 * One argv slot as an int.
 *
 * @param array<int, mixed> $argv
 */
function argv_int(array $argv, int $index): int
{
    $value = $argv[$index] ?? null;

    if (is_string($value) === true || is_int($value) === true) {
        return (int) $value;
    }

    return 0;
}

/** @var array<int, mixed> $cliArgv */
$scheme = argv_string($cliArgv, 1);
$pem = argv_string($cliArgv, 2);
$mode = argv_string($cliArgv, 3);
$total = argv_int($cliArgv, 4);
$captureFile = argv_string($cliArgv, 5);

if (in_array($scheme, ['tls', 'plain'], true) === false || $total < 1) {
    fwrite(STDERR, "bad scheme or request count\n");
    exit(1);
}

$context = $scheme === 'tls'
    ? stream_context_create(['ssl' => ['local_cert' => $pem]])
    : stream_context_create();

$errno = 0;
$errstr = '';
$server = @stream_socket_server(
    $scheme === 'tls' ? 'ssl://127.0.0.1:0' : 'tcp://127.0.0.1:0',
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    $context
);

if ($server === false) {
    fwrite(STDERR, 'listen failed: ' . $errstr . "\n");
    exit(1);
}

$address = (string) stream_socket_get_name($server, false);
$colon = strrpos($address, ':');
$port = $colon === false ? 0 : (int) substr($address, $colon + 1);

if ($port < 1) {
    fwrite(STDERR, "could not resolve the listening port from '$address'\n");
    exit(1);
}

echo 'PORT ' . $port . "\n";
flush();

for ($index = 1; $index <= $total; $index++) {
    $connection = @stream_socket_accept($server, 30);

    if ($connection === false) {
        // The TLS arms deliberately trip this: an unverified peer refuses the
        // handshake, so the listener never sees a connection at all.
        fwrite(STDERR, "accept failed before request $index\n");
        exit(2);
    }

    stream_set_timeout($connection, 15);

    $headers = '';
    while (($line = fgets($connection)) !== false && $line !== '') {
        $headers .= $line;
        if (rtrim($line, "\r\n") === '') {
            break;
        }
    }

    $body = '';
    if (preg_match('/^content-length: *(\d+)/mi', $headers, $matches) === 1) {
        $remaining = (int) $matches[1];
        while ($remaining > 0) {
            $piece = fread($connection, min(8192, $remaining));
            if ($piece === false || $piece === '') {
                break;
            }
            $body .= $piece;
            $remaining -= strlen($piece);
        }
    }

    file_put_contents(
        $captureFile,
        "=== REQUEST $index ===\n" . $headers . "=== BODY ===\n" . $body . "\n=== END ===\n",
        FILE_APPEND | LOCK_EX
    );

    respond($connection, $mode);

    @fclose($connection);

    echo 'DONE ' . $index . "\n";
    flush();
}

exit(0);

/**
 * Write the canned answer for one request.
 *
 * @param resource $connection
 */
function respond($connection, string $mode): void
{
    $json = '{"data":{"Media":{"id":1}}}';

    if ($mode === 'ok') {
        @fwrite($connection, http_head(200, 'OK', strlen($json)) . $json);
        @fflush($connection);

        return;
    }

    if ($mode === 'multi') {
        // A body far above libcurl's 16 KiB per-callback ceiling, written in
        // three separated segments: the WRITEFUNCTION sink MUST be invoked
        // several times and reassemble every byte, so the test can pin growth
        // (not just a single lucky delivery).
        $padded = '{"data":{"pad":"' . str_repeat('x', 60000) . '"}}';
        @fwrite($connection, http_head(200, 'OK', strlen($padded)));
        @fflush($connection);
        $pieces = str_split($padded, 20000);
        foreach ($pieces as $piece) {
            @fwrite($connection, $piece);
            @fflush($connection);
            usleep(60_000);
        }

        return;
    }

    if ($mode === 'headers') {
        // An informational 1xx line ahead of the real status, then the same
        // header twice: the LOWER-case spelling first, the mixed-case spelling
        // last with a different value. The HEADERFUNCTION sink must end on the
        // final status, must match the header case-insensitively (only the
        // mixed-case line can supply the answer it reports), and must take the
        // LAST value rather than the first.
        @fwrite(
            $connection,
            "HTTP/1.1 100 Continue\r\n\r\n"
            . http_head(429, 'Too Many Requests', strlen($json), "retry-after: 30\r\nRetry-AFTER: 7\r\nX-Other: z\r\n")
            . $json
        );
        @fflush($connection);

        return;
    }

    if ($mode === 'redirect-302') {
        // A fully valid JSON body on a 302: the transport must hand back the
        // status it was answered with and never re-dial the Location target.
        @fwrite(
            $connection,
            http_head(302, 'Found', strlen($json), "Location: http://127.0.0.1:1/elsewhere\r\n")
            . $json
        );
        @fflush($connection);

        return;
    }

    if ($mode === 'oversize') {
        // Past the 8 MiB response ceiling with no Content-Length at all: only
        // the streaming sink can stop this, and it must stop it at the chunk
        // that breaches the cap, not after the body materialized.
        @fwrite($connection, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
        @fflush($connection);
        $chunk = str_repeat('a', 65536);
        $written = 0;
        while ($written < 12 * 1024 * 1024) {
            if (@fwrite($connection, dechex(65536) . "\r\n" . $chunk . "\r\n") === false) {
                break;
            }
            @fflush($connection);
            $written += 65536;
        }

        return;
    }

    // 'garbage': answer with nothing at all — the transport-error arm, where
    // the verdict is a libcurl string, not an HTTP status. The caller's loop
    // closes the socket; closing it here too would double-free the resource.
    return;
}

/**
 * Status line + optional extra header lines + Content-Type/Length + close.
 */
function http_head(int $status, string $reason, int $length, string $extra = ''): string
{
    return "HTTP/1.1 $status $reason\r\n"
        . $extra
        . "Content-Type: application/json\r\n"
        . 'Content-Length: ' . $length . "\r\n"
        . "Connection: close\r\n\r\n";
}
