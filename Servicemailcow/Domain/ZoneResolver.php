<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

/** Responde a partir dos registros da zona, sem depender de propagação nem de cache. */
final class ZoneResolver implements Resolver
{
    /** @param list<array<string, mixed>> $records registros no formato do Cloudflare */
    public function __construct(private readonly array $records)
    {
    }

    /** @return list<array<string, mixed>> */
    public function at(string $host, string ...$types): array
    {
        return array_values(array_filter($this->records, static fn (array $r): bool => strtolower((string) $r['name']) === $host && in_array($r['type'], $types, true)));
    }

    public function txt(string $host): array
    {
        return array_map(static fn (array $r): string => self::text((string) $r['content']), $this->at($host, 'TXT'));
    }

    public function mx(string $host): array
    {
        return array_map(self::target(...), $this->at($host, 'MX'));
    }

    public function cname(string $host): array
    {
        return array_map(self::target(...), $this->at($host, 'CNAME'));
    }

    public function srv(string $host): array
    {
        return array_map(static fn (array $r): string => strtolower(rtrim((string) ($r['data']['target'] ?? ''), '.')) . ' ' . ($r['data']['port'] ?? ''), $this->at($host, 'SRV'));
    }

    /** @param array<string, mixed> $record */
    public static function target(array $record): string
    {
        return strtolower(rtrim((string) $record['content'], '.'));
    }

    /** O Cloudflare devolve o TXT como foi criado: com aspas, em partes, ou sem aspas. */
    public static function text(string $content): string
    {
        if (!str_starts_with($content, '"')) {
            return $content;
        }
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/s', $content, $m);

        return (string) preg_replace('/\\\\(.)/s', '$1', implode('', $m[1]));
    }
}
