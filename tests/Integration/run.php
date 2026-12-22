<?php

/**
 * SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Teste ponta a ponta contra o FOSSBilling real do docker-compose.yml.
 * Só fala com 127.0.0.1:18080 e com o mailcow falso.
 */
const BASE = 'http://127.0.0.1:18080';
const ADMIN_TOKEN = 'token-admin-de-teste-0123456789ab';

/** @return array{int, string} */
function http(string $method, string $url, ?array $data = null, array $options = [], bool $json = true): array
{
    $ch = curl_init($url);
    $headers = $options['headers'] ?? [];
    if ($data !== null) {
        $headers[] = 'Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json ? json_encode($data) : http_build_query($data));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 120]);
    if (isset($options['jar'])) {
        curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $options['jar'], CURLOPT_COOKIEJAR => $options['jar']]);
    }
    if (isset($options['auth'])) {
        curl_setopt($ch, CURLOPT_USERPWD, $options['auth']);
    }
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch); // grava o cookie jar

    return [$status, (string) $body];
}

function decode(string $what, array $response): mixed
{
    $data = json_decode($response[1], true);
    if (!is_array($data)) {
        throw new RuntimeException("$what: HTTP {$response[0]} " . substr($response[1], 0, 600));
    }
    if (!empty($data['error'])) {
        throw new DomainException("$what: " . $data['error']['message']);
    }

    return $data['result'];
}

function admin(string $method, array $data = []): mixed
{
    return decode("admin/$method", http('POST', BASE . "/api/admin/$method", $data, ['auth' => 'admin:' . ADMIN_TOKEN]));
}

final class Browser
{
    private string $jar;

    public function __construct()
    {
        $this->jar = (string) tempnam(sys_get_temp_dir(), 'jar');
        $this->page('/');
    }

    public function page(string $path): string
    {
        [$status, $body] = http('GET', BASE . $path, null, ['jar' => $this->jar]);
        if ($status !== 200) {
            throw new RuntimeException("GET $path: HTTP $status " . substr(strip_tags($body), 0, 600));
        }

        return $body;
    }

    public function call(string $method, array $data = []): mixed
    {
        preg_match('/\t\S*csrf\S*\t(\S+)$/mi', (string) file_get_contents($this->jar), $m);

        return decode($method, http('POST', BASE . "/api/$method", $data, ['jar' => $this->jar, 'headers' => ['X-CSRF-TOKEN: ' . ($m[1] ?? '')]]));
    }
}

function fake(array $data = []): array
{
    $php = 'echo file_get_contents("http://127.0.0.1/__test", false, stream_context_create(["http" => ["method" => "POST", "header" => "Content-Type: application/json", "content" => $argv[1]]]));';
    exec('docker compose -f ' . escapeshellarg(__DIR__ . '/docker-compose.yml') . ' exec -T fake php -r ' . escapeshellarg($php) . ' -- ' . escapeshellarg((string) json_encode($data ?: new stdClass())), $out, $code);
    $code === 0 || throw new RuntimeException('mailcow falso indisponível');

    return json_decode(implode('', $out), true) ?? throw new RuntimeException('mailcow falso: ' . implode(' ', $out));
}

function check(string $name, bool $ok): void
{
    echo $ok ? "  ok  $name\n" : "FALHA $name\n";
    $ok || $GLOBALS['failures'] = ($GLOBALS['failures'] ?? 0) + 1;
}

function refused(string $name, callable $callback): void
{
    try {
        $callback();
        check($name, false);
    } catch (DomainException $e) {
        check($name . ' [' . $e->getMessage() . ']', true);
    }
}

// Instalação
for ($i = 0; $i < 60 && http('GET', BASE . '/install/install.php')[0] !== 200; ++$i) {
    sleep(1);
}
[$status, $html] = http('POST', BASE . '/install/install.php?a=install', [
    'system_url' => BASE . '/', 'database_hostname' => 'db', 'database_port' => '3306', 'database_name' => 'fb', 'database_username' => 'fb', 'database_password' => 'fb',
    'admin_name' => 'Teste', 'admin_email' => 'admin@example.com', 'admin_password' => 'Teste12345', 'admin_api_token' => ADMIN_TOKEN,
    'currency_code' => 'BRL', 'currency_title' => 'Real', 'currency_format' => 'R$ {{price}}',
], [], false);
$status === 200 || throw new RuntimeException('Instalação: ' . substr(strip_tags($html), 0, 1500));

// Módulo e configuração
admin('extension/activate', ['type' => 'mod', 'id' => 'servicemailcow']);
check('tipo de produto registrado', isset(admin('product/get_types')['mailcow']));
refused('http em endereço público', fn () => admin('servicemailcow/settings_save', ['api_url' => 'http://mail.example.com', 'api_key' => 'x', 'mail_host' => 'mail.example.com']));
admin('servicemailcow/settings_save', ['api_url' => 'http://mail.test', 'api_key' => 'chave-de-teste', 'mail_host' => 'mail.test', 'reserved_domains' => "librecode.coop"]);
check('chave não é devolvida', !str_contains((string) json_encode(admin('servicemailcow/settings_get')), 'chave-de-teste'));
refused('trocar endereço exige a chave', fn () => admin('servicemailcow/settings_save', ['api_url' => 'https://outro.example', 'mail_host' => 'mail.test']));
check('conexão', admin('servicemailcow/connection_test') === 'fake');

// Produto e clientes
$product = admin('product/prepare', ['title' => 'E-mail', 'type' => 'mailcow']);
admin('product/update_config', ['id' => $product, 'config' => ['max_domains' => 2, 'rate_value' => 100]]);
admin('product/update', ['id' => $product, 'status' => 'enabled', 'setup' => 'after_order', 'pricing' => ['type' => 'free']]);
$browsers = [];
foreach (['ana', 'bia'] as $name) {
    admin('client/create', ['email' => "$name@example.com", 'first_name' => $name, 'password' => 'Teste12345', 'currency' => 'BRL', 'status' => 'active']);
    $browsers[$name] = new Browser();
    $browsers[$name]->call('guest/client/login', ['email' => "$name@example.com", 'password' => 'Teste12345']);
}
['ana' => $ana, 'bia' => $bia] = $browsers;

// Compra pelo carrinho, tentando elevar os limites
$ana->call('guest/cart/add_item', ['id' => $product, 'max_domains' => 999, 'rate_value' => 99999, 'config' => ['max_domains' => 999]]);
$ana->call('client/cart/checkout', []);
$order = (int) admin('order/get_list')['list'][0]['id'];
if (admin('order/get', ['id' => $order])['status'] !== 'active') {
    admin('order/activate', ['id' => $order]);
}
$service = $ana->call('client/order/service', ['id' => $order]);
check('limites vêm do produto', $service['limits']['max_domains'] === 2 && $service['limits']['rate_value'] === 100);
$user = $service['username'];

// Domínios
refused('domínio reservado', fn () => $ana->call('client/servicemailcow/domain_add', ['order_id' => $order, 'domain' => 'x.librecode.coop']));
$ana->call('client/servicemailcow/domain_add', ['order_id' => $order, 'domain' => 'Cliente.example']);
$row = $ana->call('client/order/service', ['id' => $order])['domains'][0];
refused('sem TXT', fn () => $ana->call('client/servicemailcow/domain_verify', ['order_id' => $order, 'id' => $row['id']]));
refused('pedido de outra pessoa', fn () => $bia->call('client/servicemailcow/domain_verify', ['order_id' => $order, 'id' => $row['id']]));
check('página pendente mostra o TXT', str_contains($ana->page("/order/service/manage/$order"), $row['verify_value']));
fake(['dns' => [$row['verify_host'] => ['outro valor', $row['verify_value']]]]);
$ana->call('client/servicemailcow/domain_verify', ['order_id' => $order, 'id' => $row['id']]);
$state = fake();
check('domínio criado com limite', $state['domains']['cliente.example']['active'] === 1 && $state['limits']['cliente.example'] === '100/d');
check('admin ativo e sem ratelimit', $state['admins'][$user]['active'] === 1 && !in_array('ratelimit', $state['acl'][$user], true));
$records = $ana->call('client/servicemailcow/domain_records', ['order_id' => $order, 'id' => $row['id']]);
check('registros DNS', array_column($records, 'type') === ['MX', 'TXT', 'TXT', 'TXT', 'CNAME', 'CNAME', 'SRV']);
$password = $ana->call('client/servicemailcow/panel_password', ['order_id' => $order]);
check('senha do painel', fake()['admins'][$user]['password'] === $password['password']);
$url = $ana->call('client/servicemailcow/panel_login', ['order_id' => $order]);
check('acesso ao painel sem senha', str_starts_with($url, 'http://mail.test/domainadmin/mailbox?sso_token=') && in_array($user, fake()['tokens'], true));
refused('painel de outra pessoa', fn () => $bia->call('client/servicemailcow/panel_login', ['order_id' => $order]));
check('página ativa', str_contains($ana->page("/order/service/manage/$order"), 'Conferir DNS de novo'));

// Cloudflare: prévia, recusas e aplicação
$token = 'token-de-teste-do-cloudflare';
fake(['zones' => ['cliente.example' => [['type' => 'MX', 'name' => 'cliente.example', 'content' => 'mx.antigo.example', 'priority' => 5]]]]);
$target = ['order_id' => $order, 'id' => $row['id'], 'token' => $token];
refused('token recusado', fn () => $ana->call('client/servicemailcow/dns_preview', ['token' => 'token-errado-0123456789'] + $target));
refused('prévia de outra pessoa', fn () => $bia->call('client/servicemailcow/dns_preview', $target));
$preview = $ana->call('client/servicemailcow/dns_preview', $target);
check('prévia avisa da troca de MX', $preview['replaces_mx'] === true && fake()['zones']['cliente.example'] === ['MX cliente.example mx.antigo.example']);
refused('aplicar sem a prévia atual', fn () => $ana->call('client/servicemailcow/dns_apply', $target + ['hash' => 'x']));
$ana->call('client/servicemailcow/dns_apply', $target + ['hash' => $preview['hash']]);
$zone = fake()['zones']['cliente.example'];
check('MX fica sem confirmação', in_array('MX cliente.example mx.antigo.example', $zone, true) && !in_array('MX cliente.example mail.test', $zone, true) && in_array('TXT cliente.example "v=spf1 mx ~all"', $zone, true));
$ana->call('client/servicemailcow/dns_apply', $target + ['hash' => $ana->call('client/servicemailcow/dns_preview', $target)['hash'], 'replace_mx' => 1]);
check('MX trocado com confirmação', array_values(preg_grep('/^MX/', fake()['zones']['cliente.example'])) === ['MX cliente.example mail.test']);
check('nada mais a mudar', $ana->call('client/servicemailcow/dns_preview', $target)['changes'] === []);

// Segundo cliente não toma o mesmo domínio
$other = (int) admin('order/create', ['client_id' => admin('client/get', ['email' => 'bia@example.com'])['id'], 'product_id' => $product, 'activate' => true]);
$bia->call('client/servicemailcow/domain_add', ['order_id' => $other, 'domain' => 'cliente.example']);
$claim = $bia->call('client/order/service', ['id' => $other])['domains'][0];
fake(['dns' => [$claim['verify_host'] => [$claim['verify_value']]]]);
refused('domínio já em uso', fn () => $bia->call('client/servicemailcow/domain_verify', ['order_id' => $other, 'id' => $claim['id']]));

// Ciclo de vida
$active = static fn (): array => [fake()['domains']['cliente.example']['active'], fake()['admins'][$user]['active']];
admin('order/suspend', ['id' => $order]);
check('suspender bloqueia', $active() === [0, 0]);
refused('cliente suspenso não abre o painel', fn () => $ana->call('client/servicemailcow/panel_login', ['order_id' => $order]));
refused('cliente suspenso não altera', fn () => $ana->call('client/servicemailcow/panel_password', ['order_id' => $order]));
admin('order/unsuspend', ['id' => $order]);
check('reativar libera', $active() === [1, 1]);
admin('order/suspend', ['id' => $order]);
admin('order/renew', ['id' => $order]);
check('renovar pedido suspenso libera', $active() === [1, 1]);
admin('order/cancel', ['id' => $order]);
check('cancelar só bloqueia', $active() === [0, 0]);
admin('order/uncancel', ['id' => $order]);
check('desfazer cancelamento libera', $active() === [1, 1]);
check('reaplicar limites', admin('servicemailcow/plan_apply', ['order_id' => $order]) === 1);

// Pedido com fatura criado pela equipe: a cobrança chega como renovação antes de existir serviço
$biaId = admin('client/get', ['email' => 'bia@example.com'])['id'];
$invoiced = (int) admin('order/create', ['client_id' => $biaId, 'product_id' => $product, 'invoice_option' => 'issue-invoice']);
$first = admin('order/get', ['id' => $invoiced]);
check('primeira cobrança ativa o pedido (' . $first['status'] . ')', $first['status'] === 'active' && !empty($first['activated_at']));
$created = $first['status'] === 'active' ? $bia->call('client/order/service', ['id' => $invoiced]) : null;
check('primeira cobrança cria o serviço', !empty($created['username']));
admin('order/renew', ['id' => $invoiced]);
check('renovar de novo mantém o serviço', $bia->call('client/order/service', ['id' => $invoiced])['username'] === ($created['username'] ?? null));
$empty = (int) admin('order/create', ['client_id' => $biaId, 'product_id' => $product]);
admin('order/update', ['id' => $empty, 'status' => 'failed_renew']);
admin('order/cancel', ['id' => $empty]);
check('pedido sem serviço pode ser cancelado', admin('order/get', ['id' => $empty])['status'] === 'canceled');

// Telas da equipe
$staff = new Browser();
$staff->page('/admin/staff/login');
$staff->call('guest/staff/login', ['email' => 'admin@example.com', 'password' => 'Teste12345']);
check('tela do pedido', str_contains($staff->page("/admin/order/manage/$order"), $user));
check('tela do produto', str_contains($staff->page("/admin/product/manage/$product"), 'Limites do plano'));
check('lista de extensões aceita o manifesto', str_contains($staff->page('/admin/extension'), 'Mailcow Email Hosting'));
check('tela de configuração', str_contains($staff->page('/admin/extension/settings/servicemailcow'), 'Conexão com o mailcow'));

// Exclusão
fake(['set' => ['cliente.example' => ['mboxes_in_domain' => 1]]]);
refused('excluir com caixas', fn () => admin('order/delete', ['id' => $order]));
check('nada foi apagado', isset(fake()['domains']['cliente.example'], fake()['admins'][$user]));
fake(['set' => ['cliente.example' => ['mboxes_in_domain' => 0]]]);
admin('order/delete', ['id' => $order]);
check('exclusão limpa o mailcow', fake()['domains'] === [] && fake()['admins'] === []);
$bia->call('client/servicemailcow/domain_verify', ['order_id' => $other, 'id' => $claim['id']]);
check('nome liberado para o novo dono', isset(fake()['domains']['cliente.example']));

exit(($GLOBALS['failures'] ?? 0) === 0 ? 0 : 1);
