<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Tests\Unit;

use Box\Mod\Servicemailcow\Mailcow\ApiClient;
use Box\Mod\Servicemailcow\Mailcow\MailcowException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ApiClientTest extends TestCase
{
    public function testStopsCallingAfterRejectedKey(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse('{"type":"error"}', ['http_code' => 401]));
        $cache = new ArrayAdapter();
        for ($i = 0; $i < 3; ++$i) {
            try {
                (new ApiClient($http, 'https://mail.test', 'chave-secreta', $cache))->version();
                self::fail();
            } catch (MailcowException $e) {
                self::assertStringNotContainsString('chave-secreta', $e->getMessage());
            }
        }
        self::assertSame(1, $http->getRequestsCount());
    }

    /** @return iterable<string, array{string, int}> */
    public static function badResponses(): iterable
    {
        yield 'html' => ['<html>', 200];
        yield 'vazio' => ['[]', 200];
        yield 'erro 500' => ['{}', 500];
        yield 'redirecionamento' => ['', 302];
        yield 'só aviso' => ['[{"type":"warning","msg":"x"}]', 200];
        yield 'sucesso e erro' => ['[{"type":"success"},{"type":"danger","msg":["x","y"]}]', 200];
    }

    #[DataProvider('badResponses')]
    public function testWriteIsOnlyAcceptedWithExplicitSuccess(string $body, int $status): void
    {
        $this->expectException(MailcowException::class);
        (new ApiClient(new MockHttpClient(new MockResponse($body, ['http_code' => $status])), 'https://mail.test', 'k'))->deleteDomain('a.com');
    }
}
