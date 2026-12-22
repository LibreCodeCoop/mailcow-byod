<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

final class SystemResolver implements Resolver
{
    public function txt(string $host): array
    {
        return array_map(
            static fn (array $r): string => isset($r['entries']) ? implode('', $r['entries']) : (string) ($r['txt'] ?? ''),
            $this->query($host, DNS_TXT, 'TXT'),
        );
    }

    public function mx(string $host): array
    {
        return array_map(static fn (array $r): string => strtolower(rtrim((string) $r['target'], '.')), $this->query($host, DNS_MX, 'MX'));
    }

    public function cname(string $host): array
    {
        return array_map(static fn (array $r): string => strtolower(rtrim((string) $r['target'], '.')), $this->query($host, DNS_CNAME, 'CNAME'));
    }

    public function srv(string $host): array
    {
        return array_map(static fn (array $r): string => strtolower(rtrim((string) $r['target'], '.')) . ' ' . $r['port'], $this->query($host, DNS_SRV, 'SRV'));
    }

    /** @return list<array<string, mixed>> */
    private function query(string $host, int $type, string $name): array
    {
        // Ponto final: impede que o "search" do resolv.conf complete o nome.
        $records = @dns_get_record($host . '.', $type) ?: [];

        return array_values(array_filter($records, static fn (array $r): bool => ($r['type'] ?? '') === $name));
    }
}
