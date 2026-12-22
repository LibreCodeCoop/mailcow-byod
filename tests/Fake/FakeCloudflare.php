<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Fake;

/** Zonas e registros em memória, com o mesmo formato da API v4 do Cloudflare. */
final class FakeCloudflare
{
    public const TOKEN = 'token-de-teste-do-cloudflare';

    public array $zones = [];
    public array $records = [];
    private int $next = 1;

    /** @param list<array> $records */
    public function zone(string $name, array $records = [], string $status = 'active'): void
    {
        $this->zones[$name] = ['id' => 'z-' . $name, 'name' => $name, 'status' => $status];
        $this->records[$this->zones[$name]['id']] = [];
        foreach ($records as $record) {
            $this->create($this->zones[$name]['id'], $record);
        }
    }

    /** @return array{int, array} */
    public function handle(string $method, string $path, array $query, ?array $body, string $authorization): array
    {
        if ($authorization !== 'Bearer ' . self::TOKEN) {
            return [403, ['success' => false, 'errors' => [['code' => 9109, 'message' => 'Invalid access token']], 'result' => null]];
        }
        if ($path === '/zones') {
            return $this->ok(array_values(array_filter($this->zones, static fn (array $z): bool => $z['name'] === $query['name'])));
        }
        $zone = explode('/', $path)[2];
        if ($method === 'GET') {
            return $this->ok(array_values($this->records[$zone]));
        }
        $backup = $this->records[$zone];
        foreach ($body['deletes'] ?? [] as $item) {
            unset($this->records[$zone][$item['id']]);
        }
        foreach ($body['patches'] ?? [] as $item) {
            $this->records[$zone][$item['id']] = $item + $this->records[$zone][$item['id']];
        }
        foreach ($body['posts'] ?? [] as $item) {
            if ($item['type'] === 'TXT' && !preg_match('/^"[^"]{1,255}"( "[^"]{1,255}")*$/', $item['content'])) {
                $this->records[$zone] = $backup;

                return [400, ['success' => false, 'errors' => [['code' => 9005, 'message' => 'Content for TXT record is invalid.']]]];
            }
            $this->create($zone, $item);
        }

        return $this->ok([]);
    }

    /** @return list<string> "TIPO nome conteúdo", em ordem */
    public function summary(string $name): array
    {
        $lines = array_map(static fn (array $r): string => $r['type'] . ' ' . $r['name'] . ' ' . $r['content'], $this->records[$this->zones[$name]['id']]);
        sort($lines);

        return $lines;
    }

    private function create(string $zone, array $record): void
    {
        $id = 'r' . $this->next++;
        if ($record['type'] === 'SRV') {
            $record['content'] = $record['data']['weight'] . ' ' . $record['data']['port'] . ' ' . $record['data']['target'];
        }
        $this->records[$zone][$id] = ['id' => $id] + $record;
    }

    /** @return array{int, array} */
    private function ok(array $result): array
    {
        return [200, ['success' => true, 'errors' => [], 'result' => $result, 'result_info' => ['total_pages' => 1]]];
    }
}
