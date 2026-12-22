<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Unit;

use Box\Mod\Servicemailcow\Domain\DnsGuide;
use Box\Mod\Servicemailcow\Domain\DomainName;
use Box\Mod\Servicemailcow\Plan;
use Box\Mod\Servicemailcow\UserException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Fake\FakeResolver;

final class DomainTest extends TestCase
{
    #[TestWith([' Exemplo.COM.br. ', 'exemplo.com.br'])]
    #[TestWith(['ação.com.br', 'xn--ao-siap.com.br'])]
    public function testNormalize(string $input, string $expected): void
    {
        self::assertSame($expected, DomainName::normalize($input));
    }

    #[TestWith([''])]
    #[TestWith(['localhost'])]
    #[TestWith(['127.0.0.1'])]
    #[TestWith(['a b.com'])]
    #[TestWith(['a.com/x'])]
    #[TestWith(['-a.com'])]
    #[TestWith(['a@b.com'])]
    #[TestWith(["a.com\nb.com"])]
    public function testInvalid(string $input): void
    {
        $this->expectException(UserException::class);
        DomainName::normalize($input);
    }

    public function testDnsStatus(): void
    {
        $dkim = ['dkim_selector' => 'dkim', 'pubkey' => 'ABC'];
        $status = static fn (FakeResolver $r): array => array_column((new DnsGuide($r, 'mail.test'))->records('a.com', $dkim), 'ok');

        self::assertSame([false, false, false, false, null, null, null], $status(new FakeResolver()));
        self::assertSame([true, true, true, true, null, null, null], $status(new FakeResolver([
            'a.com' => ['v=spf1 mx -all', 'outro'], 'dkim._domainkey.a.com' => ['v=DKIM1; k=rsa; p=ABC'], '_dmarc.a.com' => ['v=DMARC1; p=reject'],
        ], ['a.com' => ['mail.test']])));
        // MX extra, SPF duplicado e chave DKIM de outro servidor não contam como corretos.
        self::assertSame([false, false, false, false, null, null, null], $status(new FakeResolver([
            'a.com' => ['v=spf1 mx -all', 'v=spf1 a -all'], 'dkim._domainkey.a.com' => ['v=DKIM1; p=ABCD'],
        ], ['a.com' => ['mail.test', 'velho.test']])));
    }

    #[TestWith([[], 'v=spf1 mx ~all', false])]
    #[TestWith([['v=spf1 include:_spf.google.com -all'], 'v=spf1 mx include:_spf.google.com -all', false])]
    #[TestWith([['v=spf1 a:mail.test -all'], 'v=spf1 a:mail.test -all', true])]
    public function testSpfSuggestionKeepsExistingServices(array $current, string $value, bool $ok): void
    {
        $spf = (new DnsGuide(new FakeResolver(['a.com' => $current]), 'mail.test'))->records('a.com', [])[1];
        self::assertSame([$value, $ok], [$spf['value'], $spf['ok']]);
    }

    public function testRecordsMatchMailcowScreen(): void
    {
        $dkim = ['dkim_selector' => 'dkim', 'pubkey' => 'AB', 'dkim_txt' => '"v=DKIM1;k=rsa;t=s;s=email;p=A" "B"'];
        $dns = new FakeResolver([], [], ['autoconfig.a.com' => ['mail.test'], 'autodiscover.a.com' => ['outro.test']], ['_autodiscover._tcp.a.com' => ['mail.test 443']]);
        $records = array_column((new DnsGuide($dns, 'mail.test'))->records('a.com', $dkim), null, 'host');

        self::assertSame('v=DKIM1;k=rsa;t=s;s=email;p=AB', $records['dkim._domainkey.a.com']['value']);
        self::assertSame([null, true, true], [$records['autodiscover.a.com']['ok'], $records['autoconfig.a.com']['ok'], $records['_autodiscover._tcp.a.com']['ok']]);
    }

    public function testPlanRoundTripAndValidation(): void
    {
        $config = ['max_domains' => '3', 'rate_frame' => 'h', 'intruso' => 1];
        self::assertSame(['max_domains' => 3, 'rate_frame' => 'h'] + Plan::DEFAULTS, ['max_domains' => 3, 'rate_frame' => 'h'] + Plan::fromConfig($config)->toArray());
        self::assertSame(3, Plan::fromConfig($config)->toArray()['max_domains']);
        foreach ([['max_domains' => 0], ['rate_value' => -1], ['domain_quota_mb' => 10], ['rate_frame' => 'x']] as $bad) {
            try {
                Plan::fromConfig($bad);
                self::fail(json_encode($bad));
            } catch (UserException) {
            }
        }
    }
}
