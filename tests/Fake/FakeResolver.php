<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Fake;

use Box\Mod\Servicemailcow\Domain\Resolver;

final class FakeResolver implements Resolver
{
    /** @param array<string, list<string>> $txt @param array<string, list<string>> $mx */
    public function __construct(public array $txt = [], public array $mx = [], public array $cname = [], public array $srv = [])
    {
    }

    public function txt(string $host): array
    {
        return $this->txt[$host] ?? [];
    }

    public function cname(string $host): array
    {
        return $this->cname[$host] ?? [];
    }

    public function srv(string $host): array
    {
        return $this->srv[$host] ?? [];
    }

    public function mx(string $host): array
    {
        return $this->mx[$host] ?? [];
    }
}
