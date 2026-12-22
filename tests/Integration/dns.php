<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

require __DIR__ . '/../Fake/FakeCloudflare.php';
require __DIR__ . '/../Fake/FakeMailcow.php';

// DNS mínimo: responde TXT a partir do estado de teste e vazio para o resto.
$socket = stream_socket_server('udp://0.0.0.0:53', $errno, $error, STREAM_SERVER_BIND) ?: exit($error);
while (true) {
    $query = (string) stream_socket_recvfrom($socket, 512, 0, $peer);
    if (strlen($query) < 17) {
        continue;
    }
    for ($i = 12, $labels = []; ($length = ord($query[$i])) > 0; $i += $length + 1) {
        $labels[] = substr($query, $i + 1, $length);
    }
    $question = substr($query, 12, $i + 5 - 12);
    $type = unpack('n', $query, $i + 1)[1];
    $state = is_file('/tmp/state') ? @unserialize((string) file_get_contents('/tmp/state')) : false;
    $texts = $type === 16 && $state ? ($state['dns'][strtolower(implode('.', $labels))] ?? []) : [];
    $answer = '';
    foreach ($texts as $text) {
        $data = implode('', array_map(static fn (string $p): string => chr(strlen($p)) . $p, str_split($text, 255)));
        $answer .= "\xc0\x0c" . pack('nnNn', 16, 1, 0, strlen($data)) . $data;
    }
    stream_socket_sendto($socket, substr($query, 0, 2) . "\x81\x80" . pack('nnnn', 1, count($texts), 0, 0) . $question . $answer, 0, $peer);
}
