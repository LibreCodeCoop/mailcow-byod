<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Box\Mod\Servicemailcow;

/** Limites vendidos. As cotas são por domínio: o mailcow não tem total por cliente. */
final class Plan
{
    public const DEFAULTS = [
        'max_domains' => 1,
        'domain_quota_mb' => 10240,
        'mailboxes_per_domain' => 10,
        'aliases_per_domain' => 50,
        'mailbox_max_quota_mb' => 10240,
        'mailbox_default_quota_mb' => 1024,
        'rate_value' => 500,
        'rate_frame' => 'd',
    ];

    private function __construct(
        public readonly int $maxDomains,
        public readonly int $domainQuota,
        public readonly int $mailboxes,
        public readonly int $aliases,
        public readonly int $mailboxMaxQuota,
        public readonly int $mailboxDefaultQuota,
        public readonly int $rateValue,
        public readonly string $rateFrame,
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function fromConfig(array $config): self
    {
        $config = array_merge(self::DEFAULTS, array_intersect_key($config, self::DEFAULTS));
        $int = [];
        foreach (self::DEFAULTS as $key => $default) {
            if ($key === 'rate_frame') {
                continue;
            }
            $value = filter_var($config[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value === false) {
                throw new UserException("Plano mal configurado: {$key} deve ser um inteiro maior que zero.");
            }
            $int[$key] = $value;
        }
        if ($int['mailbox_max_quota_mb'] > $int['domain_quota_mb'] || $int['mailbox_default_quota_mb'] > $int['mailbox_max_quota_mb']) {
            throw new UserException('Plano mal configurado: cota padrão ≤ cota máxima da caixa ≤ cota do domínio.');
        }
        if (!in_array($config['rate_frame'], ['s', 'm', 'h', 'd'], true)) {
            throw new UserException('Plano mal configurado: rate_frame deve ser s, m, h ou d.');
        }

        return new self($int['max_domains'], $int['domain_quota_mb'], $int['mailboxes_per_domain'], $int['aliases_per_domain'],
            $int['mailbox_max_quota_mb'], $int['mailbox_default_quota_mb'], $int['rate_value'], $config['rate_frame']);
    }

    /** @return array<string, int> */
    public function domainAttributes(): array
    {
        return [
            'quota' => $this->domainQuota, 'maxquota' => $this->mailboxMaxQuota, 'defquota' => $this->mailboxDefaultQuota,
            'mailboxes' => $this->mailboxes, 'aliases' => $this->aliases,
        ];
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return array_combine(array_keys(self::DEFAULTS), array_values(get_object_vars($this)));
    }
}
