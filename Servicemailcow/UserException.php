<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow;

/** Erro cuja mensagem pode ser mostrada ao cliente. */
final class UserException extends \RuntimeException
{
    /** O TXT de verificação ainda não apareceu no DNS: a tela pode tentar de novo. */
    public const DNS_PENDING = 1404;
}
