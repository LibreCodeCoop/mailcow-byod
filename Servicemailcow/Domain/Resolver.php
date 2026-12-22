<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

interface Resolver
{
    /** @return list<string> */
    public function txt(string $host): array;

    /** @return list<string> */
    public function mx(string $host): array;

    /** @return list<string> */
    public function cname(string $host): array;

    /** @return list<string> no formato "servidor porta" */
    public function srv(string $host): array;
}
