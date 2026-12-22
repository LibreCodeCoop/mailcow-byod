<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

use Tests\Fake\FakeCloudflare;
use Tests\Fake\FakeMailcow;

require __DIR__ . '/../Fake/FakeCloudflare.php';
require __DIR__ . '/../Fake/FakeMailcow.php';

// O servidor embutido do PHP atende uma requisição por vez: não há corrida no arquivo.
$file = '/tmp/state';
$state = is_file($file) ? unserialize((string) file_get_contents($file)) : ['mailcow' => new FakeMailcow(), 'cloudflare' => new FakeCloudflare(), 'dns' => []];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true);
header('Content-Type: application/json');

if ($path === '/__test') {
    $mailcow = $state['mailcow'];
    foreach ($body['dns'] ?? [] as $host => $txt) {
        $state['dns'][$host] = $txt;
    }
    foreach ($body['put'] ?? [] as $domain => $data) {
        $mailcow->put($domain, $data);
    }
    foreach ($body['set'] ?? [] as $domain => $data) {
        $mailcow->domains[$domain] = $data + $mailcow->domains[$domain];
    }
    foreach ($body['zones'] ?? [] as $name => $records) {
        $state['cloudflare']->zone($name, $records);
    }
    $result = get_object_vars($mailcow) + ['zones' => array_map($state['cloudflare']->summary(...), array_combine(array_keys($state['cloudflare']->zones), array_keys($state['cloudflare']->zones)))];
} elseif ($path === '/domainadmin/mailbox') {
    $user = $state['mailcow']->login((string) ($_GET['sso_token'] ?? ''));
    file_put_contents($file, serialize($state));
    header('Content-Type: text/html');
    exit('<title>' . ($user === null ? 'login recusado' : 'painel de ' . htmlspecialchars($user)) . '</title>');
} elseif (str_starts_with($path, '/client/v4/')) {
    [$status, $result] = $state['cloudflare']->handle($_SERVER['REQUEST_METHOD'], substr($path, strlen('/client/v4')), $_GET, $body, $_SERVER['HTTP_AUTHORIZATION'] ?? '');
    http_response_code($status);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $status === 200) {
        // "Propaga" os TXT da zona alterada para o DNS falso.
        $texts = [];
        foreach ($state['cloudflare']->records[explode('/', $path)[4]] as $record) {
            if ($record['type'] === 'TXT') {
                $texts[$record['name']][] = str_replace(['" "', '"'], '', $record['content']);
            }
        }
        $state['dns'] = $texts + $state['dns'];
    }
} elseif (($_SERVER['HTTP_X_API_KEY'] ?? '') !== 'chave-de-teste') {
    http_response_code(401);
    $result = ['type' => 'error', 'msg' => 'authentication failed'];
} else {
    $result = $state['mailcow']->handle($_SERVER['REQUEST_METHOD'], substr($path, strlen('/api/v1/')), $body);
}
file_put_contents($file, serialize($state));
echo $result === [] ? '{}' : json_encode($result);
