<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

/**
 * O que falta mudar na zona do cliente para o e-mail funcionar.
 *
 * Só remove registros MX, e apenas com confirmação própria. Edita só SPF e DKIM.
 * Qualquer outro conflito vira aviso e fica como está.
 */
final class DnsPlan
{
    /** @var list<array{action: string, type: string, host: string, value: string, before: string, mx: bool, id: string, body: array<string, mixed>}> */
    private array $changes = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param list<array<string, mixed>> $wanted  registros do DnsGuide, avaliados com o ZoneResolver
     * @param string                     $zone    nome da zona
     */
    public function __construct(array $wanted, private readonly ZoneResolver $current, private readonly string $zone)
    {
        foreach ($wanted as $record) {
            if ($record['type'] === 'MX') {
                $this->planMx($record);
            } elseif ($record['ok'] !== true) {
                $this->plan($record);
            }
        }
    }

    /** @return array{changes: list<array<string, mixed>>, warnings: list<string>, replaces_mx: bool, hash: string} */
    public function toArray(): array
    {
        return [
            'changes' => array_map(static fn (array $c): array => array_diff_key($c, ['id' => 1, 'body' => 1]), $this->changes),
            'warnings' => $this->warnings,
            'replaces_mx' => in_array(true, array_column($this->changes, 'mx'), true),
            'hash' => $this->hash(),
        ];
    }

    /**
     * Identifica o que será alterado ou removido, para aplicar só o que foi mostrado.
     * Criações ficam de fora: não afetam o que existe e a chave DKIM só surge depois da verificação.
     */
    public function hash(): string
    {
        $existing = array_filter($this->changes, static fn (array $c): bool => $c['action'] !== 'create');

        return hash('sha256', (string) json_encode(array_map(static fn (array $c): array => [$c['action'], $c['id'], $c['before']], array_values($existing))));
    }

    /** @return array{deletes: list<array>, patches: list<array>, posts: list<array>} */
    public function operations(bool $replaceMx): array
    {
        $operations = ['deletes' => [], 'patches' => [], 'posts' => []];
        foreach ($this->changes as $change) {
            if ($change['mx'] && !$replaceMx) {
                continue;
            }
            match ($change['action']) {
                'delete' => $operations['deletes'][] = ['id' => $change['id']],
                'update' => $operations['patches'][] = ['id' => $change['id']] + $change['body'],
                default => $operations['posts'][] = $change['body'],
            };
        }

        return $operations;
    }

    /** @param array<string, mixed> $record */
    private function planMx(array $record): void
    {
        $existing = $this->current->at($record['host'], 'MX');
        $others = array_values(array_filter($existing, static fn (array $r): bool => ZoneResolver::target($r) !== $record['value']));
        foreach ($others as $other) {
            $this->add('delete', ['value' => ''] + $record, $other, true);
        }
        if (count($others) === count($existing)) {
            $this->add('create', $record, null, $others !== []);
        }
    }

    /** @param array<string, mixed> $record */
    private function plan(array $record): void
    {
        ['type' => $type, 'host' => $host] = $record;
        if ($type === 'CNAME') {
            $this->current->at($host, 'A', 'AAAA', 'CNAME') === [] ? $this->add('create', $record) : $this->keep($record);

            return;
        }
        if ($host !== $this->zone && $this->current->at($host, 'CNAME') !== []) {
            $this->warnings[] = "Já existe um CNAME em {$host}, que impede criar o registro {$type}. Ajuste manualmente.";

            return;
        }
        if ($type === 'SRV') {
            $this->current->at($host, 'SRV') === [] ? $this->add('create', $record) : $this->keep($record);

            return;
        }

        // SPF, DKIM e DMARC: só pode haver um de cada no mesmo nome.
        $kind = strtolower((string) preg_replace('/^(v=[a-z0-9]+).*$/is', '$1', $record['value']));
        $same = array_values(array_filter($this->current->at($host, 'TXT'), static fn (array $r): bool => str_starts_with(strtolower(ZoneResolver::text((string) $r['content'])), $kind)));
        if (count($same) > 1) {
            $this->warnings[] = 'Há ' . count($same) . " registros {$kind} em {$host} e só pode existir um. Junte-os manualmente.";
        } elseif ($same === []) {
            $this->add('create', $record);
        } else {
            $this->add('update', $record, $same[0]);
        }
    }

    /** @param array<string, mixed> $record */
    private function keep(array $record): void
    {
        $this->warnings[] = "Já existe outro registro em {$record['host']}. Ele foi mantido; é opcional e só afeta a configuração automática dos aplicativos.";
    }

    /**
     * @param array<string, mixed>      $record
     * @param array<string, mixed>|null $existing
     */
    private function add(string $action, array $record, ?array $existing = null, bool $mx = false): void
    {
        $before = $existing === null ? '' : ($record['type'] === 'TXT' ? ZoneResolver::text((string) $existing['content']) : (string) $existing['content']);
        $this->changes[] = [
            'action' => $action, 'type' => $record['type'], 'host' => $record['host'], 'value' => $record['value'],
            'before' => $before, 'mx' => $mx, 'id' => (string) ($existing['id'] ?? ''), 'body' => self::body($record),
        ];
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    public static function body(array $record): array
    {
        $body = ['type' => $record['type'], 'name' => $record['host']];

        return $body + match ($record['type']) {
            'TXT' => ['content' => implode(' ', array_map(static fn (string $part): string => '"' . addcslashes($part, '"\\') . '"', str_split($record['value'], 255)))],
            'SRV' => ['data' => ['priority' => $record['priority'], 'weight' => 0, 'port' => 443, 'target' => $record['value']]],
            'MX' => ['content' => $record['value'], 'priority' => $record['priority']],
            default => ['content' => $record['value'], 'proxied' => false],
        };
    }
}
