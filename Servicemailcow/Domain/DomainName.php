<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow\Domain;

use Box\Mod\Servicemailcow\UserException;

final class DomainName
{
    public static function normalize(string $input): string
    {
        $input = rtrim(mb_strtolower(trim($input)), '.');
        $ascii = $input === '' ? false : idn_to_ascii($input, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if ($ascii === false || strlen($ascii) > 253 || !preg_match('/^(?:' . $label . '\.)+(?!\d+$)' . $label . '$/D', $ascii)) {
            throw new UserException('Informe um domínio válido, por exemplo: exemplo.com.br');
        }

        return $ascii;
    }

    /** @param list<string> $reserved */
    public static function isReserved(string $domain, array $reserved): bool
    {
        foreach ($reserved as $item) {
            if ($domain === $item || str_ends_with($domain, '.' . $item)) {
                return true;
            }
        }

        return false;
    }
}
