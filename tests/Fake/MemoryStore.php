<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Fake;

use Box\Mod\Servicemailcow\Domain\Store;

final class MemoryStore implements Store
{
    public array $rows = [];
    private int $next = 1;

    public function locked(int $serviceId, callable $callback): mixed
    {
        return $callback();
    }

    public function all(int $serviceId): array
    {
        return array_values(array_filter($this->rows, static fn (array $r): bool => $r['service_id'] === $serviceId));
    }

    public function insert(int $serviceId, string $domain, string $token): void
    {
        $id = $this->next++;
        $this->rows[$id] = ['id' => $id, 'service_id' => $serviceId, 'domain' => $domain, 'token' => $token, 'status' => 'pending', 'remote_created' => null];
    }

    public function claim(int $id): bool
    {
        foreach ($this->rows as $row) {
            if ($row['id'] !== $id && $row['domain'] === $this->rows[$id]['domain'] && $row['status'] !== 'pending') {
                return false;
            }
        }
        $this->rows[$id]['status'] = 'provisioning';

        return true;
    }

    public function release(int $id): void
    {
        $this->rows[$id]['status'] = 'pending';
    }

    public function activate(int $id, ?string $remoteCreated): void
    {
        $this->rows[$id] = ['status' => 'active', 'remote_created' => $remoteCreated] + $this->rows[$id];
    }

    public function delete(int $id): void
    {
        unset($this->rows[$id]);
    }
}
