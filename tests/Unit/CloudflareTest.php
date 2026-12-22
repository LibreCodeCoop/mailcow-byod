<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Unit;

use Box\Mod\Servicemailcow\Domain\CloudflareDns;
use Box\Mod\Servicemailcow\Domain\DnsGuide;
use Box\Mod\Servicemailcow\Domain\DnsPlan;
use Box\Mod\Servicemailcow\Domain\ZoneResolver;
use Box\Mod\Servicemailcow\UserException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\Fake\FakeCloudflare;

final class CloudflareTest extends TestCase
{
    private const DKIM = ['dkim_selector' => 'dkim', 'pubkey' => 'AB', 'dkim_txt' => 'v=DKIM1;k=rsa;p=AB'];

    private FakeCloudflare $fake;

    protected function setUp(): void
    {
        $this->fake = new FakeCloudflare();
    }

    private function client(string $token = FakeCloudflare::TOKEN): CloudflareDns
    {
        return new CloudflareDns(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            self::assertStringStartsWith(CloudflareDns::API, $url);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            [$status, $data] = $this->fake->handle($method, substr((string) parse_url($url, PHP_URL_PATH), strlen('/client/v4')), $query,
                json_decode((string) ($options['body'] ?? ''), true), substr($options['normalized_headers']['authorization'][0], strlen('Authorization: ')));

            return new MockResponse((string) json_encode($data), ['http_code' => $status]);
        }), $token);
    }

    private function plan(string $domain = 'a.com', array $dkim = self::DKIM): DnsPlan
    {
        $zone = $this->client()->zone($domain);
        $current = new ZoneResolver($this->client()->records($zone['id']));

        return new DnsPlan((new DnsGuide($current, 'mail.test'))->records($domain, $dkim), $current, $zone['name']);
    }

    private function apply(DnsPlan $plan, bool $replaceMx = false): void
    {
        $this->client()->apply('z-a.com', $plan->operations($replaceMx));
    }

    public function testEmptyZoneGetsEverythingAndSecondRunChangesNothing(): void
    {
        $this->fake->zone('a.com', [['type' => 'A', 'name' => 'a.com', 'content' => '192.0.2.1'], ['type' => 'TXT', 'name' => 'a.com', 'content' => 'google-site-verification=x']]);
        $plan = $this->plan();
        self::assertFalse($plan->toArray()['replaces_mx']);
        $this->apply($plan);

        self::assertSame([
            'A a.com 192.0.2.1',
            'CNAME autoconfig.a.com mail.test',
            'CNAME autodiscover.a.com mail.test',
            'MX a.com mail.test',
            'SRV _autodiscover._tcp.a.com 0 443 mail.test',
            'TXT _dmarc.a.com "v=DMARC1; p=none"',
            'TXT a.com "v=spf1 mx ~all"',
            'TXT a.com google-site-verification=x',
            'TXT dkim._domainkey.a.com "v=DKIM1;k=rsa;p=AB"',
        ], $this->fake->summary('a.com'));
        self::assertSame([[], []], [$this->plan()->toArray()['changes'], $this->plan()->toArray()['warnings']]);
    }

    public function testExistingMailServiceIsOnlyReplacedWithConsent(): void
    {
        $this->fake->zone('a.com', [
            ['type' => 'MX', 'name' => 'a.com', 'content' => 'aspmx.l.google.com', 'priority' => 1],
            ['type' => 'MX', 'name' => 'sub.a.com', 'content' => 'outro.test', 'priority' => 1],
            ['type' => 'TXT', 'name' => 'a.com', 'content' => '"v=spf1 include:_spf.google.com ~all"'],
            ['type' => 'TXT', 'name' => '_dmarc.a.com', 'content' => 'v=DMARC1; p=reject'],
            ['type' => 'CNAME', 'name' => 'autodiscover.a.com', 'content' => 'autodiscover.outlook.com'],
        ]);
        $plan = $this->plan();
        self::assertTrue($plan->toArray()['replaces_mx']);
        self::assertCount(1, $plan->toArray()['warnings']);
        $this->apply($plan);
        $summary = $this->fake->summary('a.com');
        self::assertContains('MX a.com aspmx.l.google.com', $summary);
        self::assertNotContains('MX a.com mail.test', $summary);
        self::assertContains('TXT a.com "v=spf1 mx include:_spf.google.com ~all"', $summary);

        $this->apply($this->plan(), true);
        $summary = $this->fake->summary('a.com');
        self::assertNotContains('MX a.com aspmx.l.google.com', $summary);
        foreach (['MX a.com mail.test', 'MX sub.a.com outro.test', 'TXT _dmarc.a.com v=DMARC1; p=reject', 'CNAME autodiscover.a.com autodiscover.outlook.com'] as $line) {
            self::assertContains($line, $summary);
        }
    }

    public function testDuplicatedSpfIsLeftForThePerson(): void
    {
        $this->fake->zone('a.com', [['type' => 'TXT', 'name' => 'a.com', 'content' => 'v=spf1 a ~all'], ['type' => 'TXT', 'name' => 'a.com', 'content' => 'v=spf1 ip4:192.0.2.1 ~all']]);
        self::assertNotContains('v=spf1 mx ~all', array_column($this->plan()->toArray()['changes'], 'value'));
        self::assertCount(1, $this->plan()->toArray()['warnings']);
    }

    public function testHashChangesOnlyWhenExistingRecordsAreAffected(): void
    {
        $this->fake->zone('a.com');
        $pending = $this->plan('a.com', ['dkim_txt' => 'v=DKIM1 (depois)'] + self::DKIM)->toArray()['hash'];
        self::assertSame($pending, $this->plan()->toArray()['hash']);
        $this->fake->zone('a.com', [['type' => 'MX', 'name' => 'a.com', 'content' => 'novo.test', 'priority' => 1]]);
        self::assertNotSame($pending, $this->plan()->toArray()['hash']);
    }

    public function testLongDkimIsSplitAndRecognized(): void
    {
        $this->fake->zone('a.com');
        $key = str_repeat('Ab1+', 98);
        $dkim = ['dkim_selector' => 'dkim', 'pubkey' => $key, 'dkim_txt' => 'v=DKIM1;k=rsa;p=' . $key];
        $this->apply($this->plan('a.com', $dkim));
        self::assertSame([], $this->plan('a.com', $dkim)->toArray()['changes']);
    }

    public function testSubdomainUsesParentZone(): void
    {
        $this->fake->zone('a.com');
        self::assertSame('a.com', $this->client()->zone('mail.x.a.com')['name']);
    }

    public function testRefusals(): void
    {
        $this->fake->zone('parado.com', [], 'pending');
        foreach ([
            'parece incompleto' => fn () => $this->client('curto'),
            'recusou o token' => fn () => $this->client('outro-token-sem-acesso-123')->zone('a.com'),
            'não dá acesso' => fn () => $this->client()->zone('b.com'),
            'ainda não responde' => fn () => $this->client()->zone('parado.com'),
        ] as $expected => $callback) {
            try {
                $callback();
                self::fail($expected);
            } catch (UserException $e) {
                self::assertStringContainsString($expected, $e->getMessage());
                self::assertStringNotContainsString('outro-token', $e->getMessage());
            }
        }
    }
}
