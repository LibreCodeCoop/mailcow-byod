<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

use Box\Mod\Servicemailcow\UserException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

final class DbalStore implements Store
{
    public const TABLE = 'service_mailcow_domain';

    public function __construct(private readonly Connection $db)
    {
    }

    public function locked(int $serviceId, callable $callback): mixed
    {
        $name = 'servicemailcow_' . $serviceId;
        if ((int) $this->db->fetchOne('SELECT GET_LOCK(?, 10)', [$name]) !== 1) {
            throw new UserException('Outra operação está em andamento neste serviço. Tente de novo em instantes.');
        }

        try {
            return $callback();
        } finally {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [$name]);
        }
    }

    public function all(int $serviceId): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT id, domain, token, status, remote_created FROM ' . self::TABLE . ' WHERE service_id = ? ORDER BY domain', [$serviceId]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id']] + $r, $rows);
    }

    public function insert(int $serviceId, string $domain, string $token): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert(self::TABLE, ['service_id' => $serviceId, 'domain' => $domain, 'token' => $token, 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function claim(int $id): bool
    {
        try {
            // active_domain tem índice único: a reserva é decidida pelo banco.
            $this->db->executeStatement('UPDATE ' . self::TABLE . " SET status = 'provisioning', active_domain = domain, updated_at = ? WHERE id = ?", [date('Y-m-d H:i:s'), $id]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function release(int $id): void
    {
        $this->set($id, ['status' => 'pending', 'active_domain' => null, 'remote_created' => null]);
    }

    public function activate(int $id, ?string $remoteCreated): void
    {
        $this->set($id, ['status' => 'active', 'remote_created' => $remoteCreated]);
    }

    public function delete(int $id): void
    {
        $this->db->delete(self::TABLE, ['id' => $id]);
    }

    /** @param array<string, mixed> $values */
    private function set(int $id, array $values): void
    {
        $this->db->update(self::TABLE, $values + ['updated_at' => date('Y-m-d H:i:s')], ['id' => $id]);
    }
}
