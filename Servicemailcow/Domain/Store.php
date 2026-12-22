<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

/**
 * Domínios de cada serviço. Situações:
 *  - pending: aguardando o TXT; vários clientes podem ter o mesmo domínio pendente
 *  - provisioning: posse comprovada e nome reservado; criação remota sem confirmação
 *  - active: criado no mailcow por este módulo
 *
 * @phpstan-type Row array{id: int, domain: string, token: string, status: string, remote_created: ?string}
 */
interface Store
{
    /** Executa $callback com exclusividade para o serviço. */
    public function locked(int $serviceId, callable $callback): mixed;

    /** @return list<Row> */
    public function all(int $serviceId): array;

    public function insert(int $serviceId, string $domain, string $token): void;

    /** Reserva o nome; false quando outro serviço já o utiliza. */
    public function claim(int $id): bool;

    public function release(int $id): void;

    public function activate(int $id, ?string $remoteCreated): void;

    public function delete(int $id): void;
}
